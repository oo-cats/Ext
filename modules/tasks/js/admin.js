(() => {
  'use strict';
  const { api, button, field, select, toggle, work, feedback, schemaFields, tab } = window.ExtCommunity;

  const modes = { claim: '任务', award: '成就' };
  const periods = { day: '每日', week: '每周', month: '每月', lifetime: '终身' };
  const statuses = { draft: '未发布', active: '已发布', disabled: '已停用', archived: '已归档' };
  const participation = { automatic: '自动统计', opt_in: '先接取再统计' };
  const legacyParticipation = '领奖时检查达成条件（旧任务）';
  const postCountType = 'posts.activity_count';
  const registrationType = 'users.registration_days';
  const receivedRepliesType = 'posts.received_reply_count';
  const receivedLikesType = 'posts.received_like_count';
  const sentTipsType = 'posts.sent_tip_count';
  const graduatedInvitesType = 'invitation.graduated_count';
  const danmakuLikersType = 'canvas.current_danmaku_likers';
  const currencyRewardType = 'currency.credit';
  const groupNamesSetting = 'local-ext.achievement_group_names';
  const taskGroupsSetting = 'local-ext.task_groups';
  const taskGroupPath = '/admin/task-groups';
  const managementErrors = { messages: {
    task_group_in_use: '此分组仍被任务引用。可点「关联任务」查看。',
    task_group_name_in_use: '已有同名任务组。',
    task_group_not_found: '任务组已移除，请重新选择。',
    task_definition_in_use: '这份草稿仍被另一份任务或成就引用。',
    task_definition_published: '这项定义已经发布，可以在结束或停用后归档。',
    task_definition_archived: '请先恢复归档。',
    task_archive_requires_closed: '请先停用，或等当前与待生效版本均结束后再归档。',
    revision_conflict: '内容已更新，请重新打开后操作。',
  } };
  const activityTypes = [postCountType, receivedRepliesType, receivedLikesType, sentTipsType, graduatedInvitesType];
  const seriesCountTypes = new Set([...activityTypes, registrationType, 'posts.reply_count']);
  const conditionOrder = new Map([postCountType, registrationType, ...activityTypes.slice(1)]
    .map((type, index) => [type, index]));
  const emptyList = () => ({ query: '', status: '', request: 0, items: null });
  const listFor = (state, mode = state.mode) => (mode === 'claim' && state.groupTasks) || state.lists[mode];
  const adminListPath = params => '/admin/tasks?' + new URLSearchParams(params);
  const quiet = { showError: () => false };
  const checkReasons = { participation_required: '该用户尚未接取本期任务。',
    provider_unavailable: '无法检查此条件，请检查配置。',
    policy_unavailable: '所选 Lua 策略暂不可用。',
    runtime_unavailable: 'Lua 执行器暂不可用，请检查运行设置。',
    task_unavailable: '该任务当前不可用。',
    post_scope_unavailable: '所选标签或讨论已不存在，或访客无法查看。',
    registration_date_unavailable: '该用户的注册日期暂不可用。',
    post_likes_unavailable: '论坛点赞功能暂不可用。',
    graduation_achievement_unavailable: '请选择一项已发布的新人达标成就。' };
  const conditionFieldLabels = {
    '/condition/tagIds': '统计标签', '/condition/discussionId': '统计讨论',
    '/condition/fromDate': '起始日期', '/condition/throughDate': '结束日期',
    '/condition/minimum': '达成门槛', '/condition/minimumAverageScore': '每篇最低平均分', '/condition/boardId': '画板',
  };
  const choice = ({ typeKey, typeVersion }, mode) => {
    const params = typeKey === 'conditions.combine' ? { operator: 'all', conditions: [] } : {};
    if (activityTypes.includes(typeKey)) {
      params.minimum = 1;
      if (mode === 'award') params.timeScope = 'lifetime';
    }
    if (typeKey === registrationType) params.minimum = 0;
    if (typeKey === danmakuLikersType) {
      const board = app.forum.attribute('extCanvas');
      if (board?.id) params.boardId = board.id;
      params.minimum = 1;
    }
    return { typeKey, typeVersion, params };
  };
  const blank = (mode, catalog) => ({
    enabled: true,
    draft: {
      mode, title: '', description: '', period: mode === 'award' ? 'lifetime' : 'week',
      ...(mode === 'award' ? { autoEvaluate: false } : { participation: 'automatic', claimGraceSeconds: 0 }),
      condition: choice(catalog.conditions.find(def => def.typeKey === postCountType), mode),
      rewards: [],
    },
  });

  function newChild(parent, catalog) {
    const source = parent.publication.definition;
    const record = blank('award', catalog);
    const { draft } = record;
    draft.display = { groupKey: source.display?.groupKey ?? 'general', parentId: parent.id, position: 0,
      iconKey: source.display?.iconKey ?? null };
    draft.autoEvaluate = source.autoEvaluate ?? false;
    if (seriesCountTypes.has(source.condition.typeKey)
        && catalog.conditions.some(type => type.typeKey === source.condition.typeKey && type.typeVersion === source.condition.typeVersion)) {
      draft.condition = structuredClone(source.condition);
      draft.timeZone = source.timeZone;
    }
    delete draft.condition.params.minimum;
    record.referenceTitles = { ...parent.referenceTitles, [parent.id]: source.title };
    return record;
  }

  function groupSettings(key, fallback) {
    const raw = app.data?.settings?.[key];
    try {
      const value = raw === undefined ? fallback : JSON.parse(raw);
      return value && typeof value === 'object' && !Array.isArray(value) ? value : {};
    } catch (_) {
      return {};
    }
  }

  const groupNames = () => groupSettings(groupNamesSetting, app.forum.attribute('extAchievementGroupNames'));
  const taskGroups = () => groupSettings(taskGroupsSetting, {});
  const validGroup = key => key.length <= 80 && /^[a-z][a-z0-9_-]*(?:\.[a-z][a-z0-9_-]*)*$/.test(key);

  const savedValues = ({ draft, enabled }) => ({ draft, enabled });
  const reset = editor => {
    editor.current = structuredClone(savedValues(editor.record));
    editor.saved = JSON.stringify(editor.current);
    editor.check = null;
    editor.wikiMatches = [];
    editor.wikiSearch = '';
  };
  const isDirty = editor => JSON.stringify(editor.current) !== editor.saved;
  const grid = children => m('.ExtTasksAdmin-fields', children);
  const panel = (title, children) => m('section.ExtAdmin-panel.ExtTasksAdmin-panel', [m('h3', title), children]);
  const disclosure = (title, open, change, children) => m('details.ExtAdmin-panel.ExtTasksAdmin-panel', {
    open, ontoggle: event => { change(event.currentTarget.open); },
  }, [m('summary', title), children()]);

  const PostCountTags = {
    view({ attrs: { params, maximum } }) {
      const ids = params.tagIds ?? [];
      const docs = window.ExtDocumentTypes;
      if (!app.tagList) return m('p.ExtAdmin-meta', '标签扩展未启用。');
      return [
        m('.ExtAdmin-toolbar', [
          button(ids.length ? '更改标签' : '选择标签', () => docs.chooseTags('选择统计标签', tagIds => {
            params.tagIds = tagIds;
          }, {
            requireParentTag: false, allowResetting: false, limits: { min: { total: 1 }, max: { total: maximum } },
            selectedTags: ids.map(id => app.store.getById('tags', id)).filter(Boolean),
          })),
          ids.length ? docs.tagView(ids).labels : null,
        ]),
        ids.length > 1 ? select('标签匹配', params.tagMatch ?? 'any', [['any', '任一标签'], ['all', '全部标签']],
          value => { params.tagMatch = value; }) : null,
      ];
    },
  };

  async function searchDiscussions(state) {
    const query = state.query.trim();
    if (!query || state.loading) return;
    const id = /^#?([1-9]\d{0,18})$/.exec(query)?.[1];
    const search = new URLSearchParams({ 'fields[discussions]': 'title' });
    if (!id) {
      search.set('filter[q]', query);
      search.set('page[limit]', '8');
    }
    state.loading = true;
    state.matches = null;
    state.error = '';
    try {
      const { data } = await app.request({ url: `${app.forum.attribute('apiUrl')}/discussions${id ? '/' + id : ''}?${search}`,
        background: true, errorHandler: () => false });
      if (query === state.query.trim()) state.matches = id ? [data] : data;
    } catch (failure) {
      if (query === state.query.trim()) {
        if (id && failure.status === 404) state.matches = [];
        else state.error = '无法搜索讨论，请重试。';
      }
    } finally {
      state.loading = false;
      m.redraw();
    }
  }

  const PostCountDiscussion = {
    oninit({ state }) { state.query = ''; },
    view({ attrs: { params, titles }, state }) {
      const id = params.discussionId ?? '';
      const choices = state.matches?.map(item => [item.id, `${item.attributes.title} (#${item.id})`]) ?? [];
      if (id && !choices.some(([value]) => value === id)) {
        choices.unshift([id, titles.get(id) ?? '#' + id]);
      }
      return [
        m('.ExtTasksAdmin-discussionSearch', [
          field('搜索讨论', state.query, value => {
            state.query = value;
            state.matches = null;
            state.error = '';
          }, { type: 'search', placeholder: '标题或 ID', maxlength: 200, onkeydown: event => {
            if (event.key === 'Enter') {
              event.preventDefault();
              searchDiscussions(state);
            }
          } }),
          button(state.loading ? '搜索中…' : '搜索', () => searchDiscussions(state), state.loading || !state.query.trim()),
        ]),
        choices.length ? select('统计讨论', id, [['', '请选择'], ...choices], value => {
          params.discussionId = value;
          const selected = state.matches?.find(item => item.id === value);
          if (selected) titles.set(value, selected.attributes.title);
        }) : null,
        state.error || state.matches?.length === 0 ? m('p.ExtAdmin-meta[role=status]', state.error || '未找到讨论。') : null,
      ];
    },
  };

  const Lookup = {
    oninit({ state }) { state.query = ''; state.request = 0; },
    onbeforeupdate({ attrs, state }, old) {
      if (attrs.label === old.attrs.label && attrs.groupKey === old.attrs.groupKey) return;
      ++state.request;
      Object.assign(state, { query: '', open: false, loading: false, rows: null, error: false });
    },
    onremove({ state }) { state.removed = true; },
    view({ attrs, state }) {
      const search = async () => {
        const query = state.query.trim();
        if (!query && !attrs.browse || state.loading) return;
        const request = ++state.request;
        state.loading = true;
        state.error = false;
        state.rows = null;
        try {
          const rows = await attrs.search(query);
          if (request === state.request && query === state.query.trim()) state.rows = rows;
        } catch (_) {
          if (request === state.request) state.error = true;
        } finally {
          if (request === state.request) state.loading = false;
          if (!state.removed) m.redraw();
        }
      };

      return m('.ExtTasksAdmin-lookup', [
        m('.ExtAdmin-toolbar', [m('strong', attrs.label), attrs.selected ? m('span', attrs.selected) : null,
          button(state.open ? '收起' : attrs.selected ? '更改' : attrs.chooseLabel, () => {
            state.open = !state.open;
            if (state.open && attrs.browse && !state.rows && !state.loading) search();
          }),
          attrs.selected && attrs.clear ? button('清除', attrs.clear) : null,
        ]),
        state.open ? [
          m('form.ExtTasksAdmin-discussionSearch', { onsubmit: event => { event.preventDefault(); search(); } }, [
            field(attrs.searchLabel, state.query, value => { state.query = value; }, { type: 'search', maxlength: 200, oncreate: ({ dom }) => dom.focus() }),
            m('button.Button[type=submit]', { disabled: state.loading || !attrs.browse && !state.query.trim() }, '搜索'),
          ]),
          state.loading ? m('p.ExtAdmin-meta[role=status]', '正在搜索…') : null,
          state.error ? m('p.ExtAdmin-meta[role=status]', '搜索失败，请重试。') : null,
          state.rows?.length === 0 ? m('p.ExtAdmin-meta[role=status]', '没有匹配结果。') : null,
          state.rows?.length ? m('ul.ExtTasksAdmin-choiceList', state.rows.map(row => m('li', { key: row.id },
            m('button.Button[type=button]', { onclick: () => { attrs.select(row); state.open = false; } }, row.label)))) : null,
        ] : null,
      ]);
    },
  };

  function definitionLookup(label, mode, value, editor, change, options = {}) {
    return m(Lookup, {
      label, selected: value ? editor.references[value] ?? '#' + value : null,
      groupKey: options.groupKey,
      chooseLabel: mode === 'award' ? '选择成就' : '选择任务', searchLabel: '名称或 #ID', browse: true,
      search: async q => {
        const { data } = await api(adminListPath({ mode, order: 'recent', published: '1', limit: '12',
          ...(q ? { q } : {}), ...(options.groupKey ? { groupKey: options.groupKey } : {}),
        }), 'GET', undefined, quiet);
        return data.filter(row => row.id !== editor.record.id).map(row => ({ id: row.id, label: row.title }));
      },
      select: row => { editor.references[row.id] = row.label; change(row.id); },
      clear: options.clear ? () => change(null) : null,
    });
  }

  async function findMembers(search) {
    const id = /^#?([1-9]\d{0,18})$/.exec(search)?.[1];
    const params = new URLSearchParams({ 'fields[users]': 'username,displayName' });
    if (!id) {
      params.set('filter[q]', search);
      params.set('page[limit]', '10');
    }
    const url = app.forum.attribute('apiUrl') + '/users' + (id ? '/' + id : '') + '?' + params;
    try {
      const { data } = await app.request({ url, background: true, errorHandler: () => false });
      return (id ? [data] : data).map(user => ({ id: user.id,
        label: user.attributes.displayName && user.attributes.displayName !== user.attributes.username
          ? `${user.attributes.displayName} (@${user.attributes.username})` : '@' + user.attributes.username }));
    } catch (error) {
      if (id && error.status === 404) return [];
      throw error;
    }
  }

  const timeZoneLabel = draft => draft.timeZone ? ' ' + draft.timeZone + ' ' : '论坛时区';
  const optionalNumber = (label, params, name, attrs, change = Number) => field(label, params[name], value => {
    if (value === '') delete params[name];
    else params[name] = change(value);
  }, { type: 'number', ...attrs });

  function postRequirements(params, schema) {
    const configured = ['minimumBodyCharacters', 'minimumRaters', 'minimumAverageScore'].some(name => params[name] !== undefined);
    return m('details.ExtTasksAdmin-postRequirements', { oncreate: ({ dom }) => { dom.open = configured; } }, [
      m('summary', '正文与评分要求（选填）'),
      grid([
        optionalNumber('每篇最少正文字符数', params, 'minimumBodyCharacters', { min: 1, max: schema.properties.minimumBodyCharacters.maximum }),
        optionalNumber('每篇最低评分人数', params, 'minimumRaters', { min: 1, max: schema.properties.minimumRaters.maximum }),
        optionalNumber('每篇最低平均分（0–100）', params, 'minimumAverageScore', { min: 0, max: 100, step: .01 }, String),
      ]),
      m('p.ExtAdmin-meta', '同一篇帖子须满足所填的全部要求。正文字符数扣除引用、格式标记和空白。'),
    ]);
  }

  function activityCountFields(type, params, draft, schema, editor) {
    const metric = params.metric ?? 'all';
    const replyTo = params.replyTo ?? 'discussion';
    const scope = params.scope ?? 'forum';
    const timeScope = params.timeScope ?? 'period';
    const isPostCount = type === postCountType;
    const isReceivedReplies = type === receivedRepliesType;
    const note = {
      [postCountType]: '统计访客可见的正式帖子。',
      [receivedRepliesType]: replyTo === 'post' ? '统计他人在同一主题中引用自己的楼层或发布的嵌套回复。' : '统计他人在自己发布的公开主题下发出的回复。',
      [receivedLikesType]: '按他人的实际点赞时间统计。取消点赞会减少计数。',
      [sentTipsType]: '按打赏成功的时间统计。',
      [graduatedInvitesType]: '每位受邀人只计一次，计入时间以邮箱验证与成就认定中较晚者为准。',
    }[type];

    return [
      grid([
        isPostCount ? select('统计哪些帖子', metric, [['first', '只计主题首帖'], ['all', '主题首帖和回复'], ['replies', '只计回复']],
          value => { params.metric = value; }) : null,
        isReceivedReplies ? select('统计哪些回复', replyTo, [['discussion', '回复我的主题'], ['post', '直接回复我的楼层']],
          value => { params.replyTo = value; }) : null,
        optionalNumber(schema.properties.minimum.title, params, 'minimum', { min: 1, max: schema.properties.minimum.maximum }),
        (isPostCount && metric !== 'first' || isReceivedReplies && replyTo === 'discussion')
          ? toggle('包含嵌套回复', params.includeNested ?? false, value => { params.includeNested = value; }) : null,
      ]),
      grid([
        schema.properties.scope ? select('统计范围', scope,
          [['forum', '全站'], ...(app.tagList || scope === 'tags' ? [['tags', '指定标签']] : []), ['discussion', '指定讨论']],
          value => { params.scope = value; }) : null,
        select('统计时间', timeScope, [['period', draft.mode === 'award' ? '成就有效期' : '本周期'], ['lifetime', '累计'], ['dates', '指定日期区间']],
          value => { params.timeScope = value; }),
      ]),
      scope === 'tags' ? m(PostCountTags, { params, maximum: schema.properties.tagIds.maxItems }) : null,
      scope === 'discussion' ? m(PostCountDiscussion, { params, titles: editor.discussionTitles }) : null,
      timeScope === 'dates' ? [
        grid([
          field('起始日期', params.fromDate, value => { params.fromDate = value; }, { type: 'date' }),
          field('结束日期', params.throughDate, value => { params.throughDate = value; }, { type: 'date', min: params.fromDate }),
        ]),
        m('p.ExtAdmin-meta', `含首尾两天，按${timeZoneLabel(draft)}计算。`),
      ] : null,
      m('p.ExtAdmin-meta', note + (draft.participation === 'opt_in' ? '接取后开始计数。' : '')),
      isPostCount ? postRequirements(params, schema) : null,
    ];
  }

  const CanvasBoardField = {
    oninit({ attrs: { state } }) {
      if (!state.canvasBoards && !state.canvasBoardsLoading) this.load(state);
    },

    async load(state) {
      state.canvasBoardsLoading = true;
      try {
        state.canvasBoards = (await api('/canvas/boards')).data;
      } catch (error) {
        if (!error?.alert) app.alerts.show({ type: 'error' }, '无法读取画板，请重试。');
      } finally {
        state.canvasBoardsLoading = false;
        m.redraw();
      }
    },

    view({ attrs: { params, state } }) {
      if (state.canvasBoardsLoading) return m('p.ExtAdmin-meta[role=status]', '正在读取画板…');
      if (!state.canvasBoards) return button('重试读取画板', () => this.load(state));
      const id = params.boardId;
      const choices = [['', '请选择画板'], ...state.canvasBoards.map(board => [board.id, board.title])];
      if (id && !choices.some(([key]) => key === id)) choices.push([id, `画板 #${id}（暂不可用）`]);
      return select('画板', id ?? '', choices, value => {
        if (value) params.boardId = value;
        else delete params.boardId;
      });
    },
  };

  function bindingFields(current, schema, state, editor) {
    const draft = editor.current.draft;
    const activity = schema && activityTypes.includes(current.typeKey) ? activityCountFields(current.typeKey, current.params, draft, schema, editor) : null;
    const reference = { 'tasks.completed_periods': ['taskId', 'claim', '要统计达成期数的任务'],
      'achievements.has_award': ['achievementId', 'award', '须获得的成就'],
      [graduatedInvitesType]: ['achievementId', 'award', '受邀人须获得的成就'] }[current.typeKey];
    if (reference && schema) {
      const [name, mode, title] = reference;
      const value = current.params[name] ?? '';
      const properties = Object.fromEntries(Object.entries(schema.properties).filter(([key]) => key !== name));
      return [definitionLookup(title, mode, value, editor, id => { current.params[name] = id; }),
        activity ?? schemaFields({ properties }, current.params)];
    }
    if (activity) return activity;
    if (current.typeKey === danmakuLikersType && schema) {
      return [grid([m(CanvasBoardField, { params: current.params, state }),
        optionalNumber('最低点赞人数', current.params, 'minimum', { min: 1, max: schema.properties.minimum.maximum })]),
      m('p.ExtAdmin-meta', '按画板当前版本和任务时间统计有效赞，同一成员只计一次。')];
    }
    if (current.typeKey === registrationType) return [grid(schemaFields(schema, current.params)),
      m('p.ExtAdmin-meta', `按${timeZoneLabel(draft)}的自然日计算。填 0 表示注册当天即可达成。`)];
    if (current.typeKey === currencyRewardType && schema && state.currencies) {
      const id = current.params.currencyId;
      const choices = [['', '请选择币种'], ...state.currencies
        .filter(currency => currency.enabled || currency.id === id)
        .map(currency => [currency.id, `${currency.name}（${currency.code}${currency.enabled ? '' : '，已停用'}）`])];
      if (id && !choices.some(([value]) => value === id)) choices.push([id, `币种 #${id}（不可用）`]);
      const { currencyId, ...properties } = schema.properties;
      return grid([
        select(currencyId.title, id ?? '', choices, value => {
          if (value) current.params.currencyId = value;
          else delete current.params.currencyId;
        }),
        ...schemaFields({ properties }, current.params),
      ]);
    }
    if (current.typeKey === 'wiki.fields_edited') {
      return [grid([field('Wiki 条目 ID', current.params.entryId, id => { current.params.entryId = id; }),
        field('搜索 Wiki 条目', editor.wikiSearch, text => { editor.wikiSearch = text; })]),
        button('搜索 Wiki', () => work(state, async () => {
          editor.wikiMatches = (await api('/wiki/suggestions?q=' + encodeURIComponent(editor.wikiSearch.trim()))).data;
        }), state.busy || !editor.wikiSearch.trim()),
        editor.wikiMatches.length ? select('Wiki 搜索结果', current.params.entryId ?? '',
          [['', '请选择'], ...editor.wikiMatches.map(item => [item.id, item.title])],
          id => { if (id) current.params.entryId = id; }) : null];
    }
    return grid(schemaFields(schema, current.params));
  }

  const bindingKey = binding => `${binding.typeKey}@${binding.typeVersion}`;

  function rewardBinding(current, defs, change, state, editor) {
    const key = bindingKey(current);
    const definition = defs.find(def => bindingKey(def) === key);
    return [select('奖励类型', key, [
      ...(!definition ? [[key, key]] : []),
      ...defs.map(def => [bindingKey(def), def.label]),
    ], id => change(choice(defs.find(def => bindingKey(def) === id), editor.current.draft.mode))),
    bindingFields(current, definition?.paramsSchema, state, editor)];
  }

  const combineType = 'conditions.combine';
  const luaType = 'lua.policy';
  const isConditionGroup = condition => condition.typeKey === combineType;
  const conditionOperators = [
    ['all', '满足全部条件'], ['any', '满足任一条件'], ['at_least', '至少满足指定项数'],
  ];
  const conditionCategories = [
    ['发帖与互动', ['posts']],
    ['账号与邀请', ['users', 'invitation']],
    ['任务与成就', ['tasks', 'achievements']],
    ['Wiki 与画板', ['wiki', 'canvas']],
    ['高级条件', ['lua']],
    ['其他条件', []],
  ];

  function conditionChoices(definitions) {
    const groups = conditionCategories.map(([label]) => ({ label, types: [] }));
    const sorted = definitions.filter(def => !isConditionGroup(def))
      .sort((left, right) => (conditionOrder.get(left.typeKey) ?? 100) - (conditionOrder.get(right.typeKey) ?? 100));
    for (const def of sorted) {
      const index = conditionCategories.findIndex(([, namespaces]) => namespaces.includes(def.typeKey.split('.')[0]));
      groups[index < 0 ? groups.length - 1 : index].types.push(def);
    }
    return groups.filter(group => group.types.length);
  }

  function groupThresholdInvalid({ operator, minimum, conditions }) {
    return operator === 'at_least' && (!Number.isInteger(minimum) || minimum < 1 || minimum > conditions.length);
  }

  function anyCondition(condition, test) {
    return test(condition) || isConditionGroup(condition) && condition.params.conditions.some(child => anyCondition(child, test));
  }

  const invalidCombination = condition => anyCondition(condition, item => isConditionGroup(item) && groupThresholdInvalid(item.params));

  function conditionSummary(condition, definition, editor) {
    const { typeKey, params } = condition;
    const { draft } = editor.current;
    const notes = [];
    const count = params.minimum;
    const reference = (id, fallback) => id ? `「${editor.references[id] ?? '#' + id}」` : fallback;
    let text = definition?.label ?? typeKey;
    if (isConditionGroup(condition)) {
      const rule = { all: '满足全部', any: '满足任一', at_least: `至少满足 ${count ?? '…'} 条` };
      return [`条件组 · ${rule[params.operator] ?? rule.all}（${params.conditions.length} 条）`,
        invalidCombination(condition) ? ['请调整组内至少须满足的条件数。'] : []];
    }
    if (count != null) {
      switch (typeKey) {
        case postCountType:
          text = params.metric === 'first' ? `发布至少 ${count} 篇主题首帖`
            : params.metric === 'replies' ? `发布至少 ${count} 条回复` : `发帖至少 ${count} 篇`;
          break;
        case receivedRepliesType:
          text = `收到至少 ${count} 条${params.replyTo === 'post' ? '楼层回复' : '主题回复'}`;
          break;
        case receivedLikesType: text = `帖子获赞至少 ${count} 次`; break;
        case danmakuLikersType: text = `弹幕获得至少 ${count} 位成员点赞`; break;
        case sentTipsType: text = `打赏帖子至少 ${count} 次`; break;
        case graduatedInvitesType: text = `至少 ${count} 位受邀人获得${reference(params.achievementId, '指定成就')}`; break;
        case 'posts.reply_count': text = `发布至少 ${count} 条公开回复（含嵌套）`; break;
        case 'invitation.confirmed_count': text = `至少 ${count} 位受邀人验证邮箱`; break;
      }
    }
    if (typeKey === registrationType && count != null) {
      text = count === 0 ? '完成注册' : `注册满 ${count} 个自然日`;
    }
    if (typeKey === 'tasks.completed_periods') {
      const task = reference(params.taskId, '指定任务');
      text = count == null ? `达成${task}` : `达成${task}至少 ${count} 期`;
      if (params.window?.from || params.window?.until) {
        notes.push([params.window.from && `从 ${params.window.from} 起`, params.window.until && `截至 ${params.window.until}`]
          .filter(Boolean).join('，'));
      }
      if (!params.taskId) notes.push('待选择任务');
    }
    if (typeKey === 'achievements.has_award') {
      text = `获得${reference(params.achievementId, '指定成就')}`;
      if (!params.achievementId) notes.push('待选择成就');
    }
    if (typeKey === graduatedInvitesType && !params.achievementId) notes.push('待选择成就');
    if (definition?.paramsSchema?.properties?.minimum && count == null) notes.push('待填写门槛');

    if (activityTypes.includes(typeKey)) {
      const time = params.timeScope === 'lifetime' ? '累计' : params.timeScope === 'dates'
        ? `${params.fromDate || '待填起始日期'} 至 ${params.throughDate || '待填结束日期'}`
        : draft.mode === 'award' ? '成就有效期' : '本周期';
      text = `${time} · ${text}`;
      if (typeKey === postCountType || typeKey === receivedRepliesType || typeKey === receivedLikesType) {
        if (params.scope === 'tags') {
          const names = (params.tagIds ?? []).map(id => app.store.getById('tags', id)?.name() ?? '#' + id);
          notes.push(names.length ? `${names.length > 1 ? params.tagMatch === 'all' ? '全部标签 ' : '任一标签 ' : '标签 '}${names.join('、')}` : '待选择标签');
        } else if (params.scope === 'discussion') {
          const id = params.discussionId;
          notes.push(id ? `讨论「${editor.discussionTitles.get(id) ?? '#' + id}」` : '待选择讨论');
        } else notes.push('全站');
      }
      if (draft.participation === 'opt_in') notes.push('接取后计数');
    }
    if (typeKey === postCountType && params.metric !== 'first') {
      const posts = params.metric === 'replies' ? '' : '主题首帖和';
      notes.push(params.includeNested ? posts + '回复（含嵌套）' : posts + '非嵌套回复');
    }
    if (typeKey === receivedRepliesType && params.replyTo !== 'post' && params.includeNested) notes.push('含嵌套回复');
    if (typeKey === postCountType) {
      for (const [key, label, unit] of [
        ['minimumBodyCharacters', '每篇正文至少', '字符'], ['minimumRaters', '每篇至少', '人评分'],
        ['minimumAverageScore', '每篇平均分至少', ''],
      ]) {
        if (params[key] !== undefined) notes.push(`${label} ${params[key]} ${unit}`.trim());
      }
    }
    if (typeKey === 'wiki.fields_edited') notes.push(params.entryId ? `Wiki 条目 #${params.entryId}` : '待选择 Wiki 条目');
    if (typeKey === danmakuLikersType) {
      const board = app.forum.attribute('extCanvas');
      notes.push(params.boardId ? (board?.id === params.boardId ? board.title : `画板 #${params.boardId}`) : '待选择画板', '当前画板版本');
      if (draft.participation === 'opt_in') notes.push('接取后计数');
    } else if (typeKey.startsWith('canvas.')) {
      notes.push(params.boardId ? `画板 #${params.boardId}` : '待填写画板 ID');
      if (count != null) notes.push(`至少 ${count}`);
    }
    if (typeKey === luaType && params.bindingKey) notes.push(params.bindingKey);
    return [text, notes];
  }

  function conditionOperator(group, disabled, nested) {
    const params = group.params;
    return m('select.FormControl', {
      'aria-label': nested ? '组内达成方式' : '达成方式', value: params.operator, disabled,
      onchange: ({ target }) => {
        params.operator = target.value;
        if (params.operator === 'at_least') params.minimum ??= Math.min(2, params.conditions.length);
        else delete params.minimum;
      },
    }, conditionOperators.map(([value, label]) => m('option', { value }, label)));
  }

  function conditionThreshold(group) {
    const params = group?.params;
    if (params?.operator !== 'at_least') return null;
    return [
      optionalNumber('至少满足几条条件', params, 'minimum', { min: 1, max: params.conditions.length,
        'aria-invalid': groupThresholdInvalid(params) ? 'true' : undefined }),
      groupThresholdInvalid(params) ? m('p.ExtTasksAdmin-conditionNotice.ExtAdmin-meta[role=status]',
        `请输入 1 到 ${params.conditions.length} 之间的整数。`) : null,
    ];
  }

  function conditionPicker(ctx, group, depth) {
    const { ui, draft } = ctx;
    const picker = ui.picker;
    const replacing = picker.action === 'replace';
    const addingGroup = picker.action === 'group';
    const query = picker.query.trim().toLowerCase();
    const options = ui.choices.map(({ label, types }) => ({ label, types: types.filter(def =>
      (replacing || def.typeKey !== luaType) && (!query || (label + def.label + def.typeKey).toLowerCase().includes(query))) }))
      .filter(({ types }) => types.length);
    const setAction = action => { ui.picker = { group, action, query: '' }; };
    const choose = def => {
      if (replacing && !window.confirm('用选中的单条条件替换当前条件组？')) return;
      const next = choice(def, draft.mode);
      if (replacing) {
        if (ctx.editor.child && seriesCountTypes.has(next.typeKey)) delete next.params.minimum;
        draft.condition = next;
      } else {
        const parent = group ?? choice(ui.combine, draft.mode);
        if (!group) {
          parent.params.conditions.push(draft.condition);
          draft.condition = parent;
        }
        if (addingGroup) {
          const nested = choice(ui.combine, draft.mode);
          nested.params.conditions.push(next);
          parent.params.conditions.push(nested);
          ui.expanded.add(nested);
        } else parent.params.conditions.push(next);
      }
      ui.editing = next;
      ui.picker = null;
      ui.focus = next;
    };
    const cancel = () => { ui.picker = null; ui.focus = group ?? draft; };
    return m('.ExtTasksAdmin-conditionPicker', {
      onkeydown: event => {
        if (event.key !== 'Escape') return;
        event.preventDefault();
        cancel();
      },
    }, [
      m('.ExtTasksAdmin-conditionSearch', [
        field(replacing ? '搜索替换条件' : addingGroup ? '搜索组内第一条条件' : '搜索条件',
          picker.query, value => { picker.query = value; }, { type: 'search',
            placeholder: '输入条件名称', oncreate: ({ dom }) => dom.focus() }),
        button('取消', cancel),
      ]),
      options.length ? m('.ExtTasksAdmin-conditionResults', { role: 'region', 'aria-label': '可选条件', tabindex: 0 },
        options.map(({ label, types }) => m('section.ExtTasksAdmin-conditionChoices', { key: label }, [
          m('h4', label),
          m('ul.ExtTasksAdmin-choiceList', types.map(def => m('li', { key: bindingKey(def) },
            button(def.label, () => choose(def))))),
        ]))) : m('p.ExtTasksAdmin-conditionNotice.ExtAdmin-meta[role=status]', '没有匹配的条件。'),
      m('.ExtTasksAdmin-conditionActions', [
        addingGroup || replacing ? button('返回条件选择', () => setAction('add')) : [
          depth < 2 && ui.combine ? button('添加条件组', () => setAction('group')) : null,
          depth === 0 && group ? button('改用单条条件', () => setAction('replace')) : null,
        ],
      ]),
    ]);
  }

  function conditionFields(ctx, condition, group, definition) {
    const { ui, draft, editor, state } = ctx;
    const key = bindingKey(condition);
    const typeSelect = m('label.ExtCommunity-field', ['条件类型', m('select.FormControl', {
      value: key, onchange: ({ target }) => {
        const next = choice(ui.definitions.get(target.value), draft.mode);
        if (group) group.params.conditions[group.params.conditions.indexOf(condition)] = next;
        else {
          if (editor.child && seriesCountTypes.has(next.typeKey)) delete next.params.minimum;
          draft.condition = next;
        }
        ui.editing = next;
        ui.focus = next;
      },
    }, [
      !definition ? m('option', { value: key }, condition.typeKey) : null,
      ui.choices.map(({ label, types }) => {
        const options = types.filter(def => !group || def.typeKey !== luaType);
        return options.length ? m('optgroup', { label }, options.map(def => m('option', { value: bindingKey(def) }, def.label))) : null;
      }),
    ])]);
    return [typeSelect, bindingFields(condition, definition?.paramsSchema, state, editor)];
  }

  function conditionRow(ctx, condition, parent, depth) {
    const { ui, disabled, editor } = ctx;
    const grouped = isConditionGroup(condition);
    const open = grouped ? ui.expanded.has(condition) : ui.editing === condition;
    const id = ui.keys.get(condition) ?? ++ui.sequence;
    ui.keys.set(condition, id);
    const fieldsId = 'ext-task-condition-' + id;
    const definition = ui.definitions.get(bindingKey(condition));
    const [title, notes] = conditionSummary(condition, definition, editor);
    const close = () => {
      if (grouped) ui.expanded.delete(condition);
      else ui.editing = null;
      ui.picker = null;
      ui.focus = condition;
    };
    const actions = disabled ? null : m('.ExtTasksAdmin-conditionActions', [
      button('完成', close),
      parent?.params.conditions.length > 1 ? button('移除条件', () => {
        const rows = parent.params.conditions;
        const index = rows.indexOf(condition);
        rows.splice(index, 1);
        close();
        ui.focus = rows[Math.min(index, rows.length - 1)];
      }) : null,
    ]);
    return m('li.ExtTasksAdmin-condition', { key: id }, [
      m('.ExtTasksAdmin-conditionRow', [
        m('.ExtTasksAdmin-conditionSummary', [m('p', title), notes.length ? m('small', notes.join(' · ')) : null]),
        grouped || !disabled ? m('button.Button.Button--link[type=button]', {
          'aria-expanded': String(open), 'aria-controls': open ? fieldsId : undefined,
          'aria-label': (open ? '收起' : grouped ? '展开' : '编辑') + ' · ' + title,
          oncreate: ({ dom }) => { if (ui.focus === condition) { dom.focus(); ui.focus = null; } },
          onupdate: ({ dom }) => { if (ui.focus === condition) { dom.focus(); ui.focus = null; } },
          onclick: () => {
            if (open) { close(); return; }
            if (grouped) ui.expanded.add(condition);
            else ui.editing = condition;
            ui.picker = null;
          },
        }, open ? '收起' : grouped ? '展开' : '编辑') : null,
      ]),
      open ? grouped ? m('.ExtTasksAdmin-conditionGroup', { id: fieldsId }, [
        m('.ExtTasksAdmin-conditionHeader', [m('h4', '组内条件'), conditionOperator(condition, disabled, true)]),
        conditionList(ctx, condition, depth + 1), actions,
      ]) : !disabled ? m('.ExtTasksAdmin-conditionFields', { id: fieldsId }, [
        conditionFields(ctx, condition, parent, definition), actions,
      ]) : null : null,
    ]);
  }

  function conditionList(ctx, group = null, depth = 0) {
    const { ui, draft, disabled } = ctx;
    const conditions = group?.params.conditions ?? [draft.condition];
    const limit = ui.combine?.paramsSchema?.properties?.conditions?.maxItems ?? 12;
    const canAdd = !disabled && (group || ui.combine && draft.condition.typeKey !== luaType);
    const target = group ?? draft;
    return [
      group ? m('fieldset.ExtTasksAdmin-form', { disabled }, conditionThreshold(group)) : null,
      m('ul.ExtTasksAdmin-conditions', conditions.map(condition => conditionRow(ctx, condition, group, depth))),
      canAdd ? m('.ExtTasksAdmin-conditionAdd', [
        ui.picker?.group === group ? conditionPicker(ctx, group, depth) : [
          m('button.Button.Button--link[type=button]', {
            disabled: conditions.length >= limit,
            title: conditions.length >= limit ? `每组最多 ${limit} 条条件` : undefined,
            oncreate: ({ dom }) => { if (ui.focus === target) { dom.focus(); ui.focus = null; } },
            onclick: () => { ui.picker = { group, action: 'add', query: '' }; },
          }, '＋ 添加条件'),
          depth === 0 && conditions.length >= limit ? button('改用单条条件',
            () => { ui.picker = { group, action: 'replace', query: '' }; }) : null,
        ],
      ]) : null,
    ];
  }

  const ConditionEditor = {
    oninit({ attrs: { state }, state: ui }) {
      ui.definitions = new Map(state.catalog.conditions.map(def => [bindingKey(def), def]));
      ui.choices = conditionChoices(state.catalog.conditions);
      ui.combine = state.catalog.conditions.find(isConditionGroup);
      ui.sequence = 0;
    },
    view({ attrs: { state, editor }, state: ui }) {
      const { draft } = editor.current;
      if (ui.draft !== draft) {
        Object.assign(ui, { draft, expanded: new WeakSet(), keys: new WeakMap(), picker: null, editing: null, focus: null });
        if (app.tagList && anyCondition(draft.condition, item =>
          item.params.tagIds?.some(id => !app.store.getById('tags', id)))) app.tagList.load(['parent']).then(() => m.redraw(), () => {});
      }
      const group = isConditionGroup(draft.condition) ? draft.condition : null;
      const disabled = editor.record.termsLocked;
      return m('section.ExtAdmin-panel.ExtTasksAdmin-panel.ExtTasksAdmin-conditionPanel', [
        m('.ExtTasksAdmin-conditionHeader', [m('h3', '达成条件'), group ? conditionOperator(group, disabled, false) : null]),
        conditionList({ ui, state, draft, editor, disabled }, group),
      ]);
    },
  };

  async function loadDefinitions(state, mode, cursor = null, list = listFor(state, mode)) {
    if (state.removed || cursor && list.loading) return;
    const request = ++list.request;
    const search = list.query.trim();
    list.loading = true;
    list.error = false;
    list.retry = cursor;
    try {
      const { data, meta } = await api(adminListPath({ mode, order: 'recent', limit: '25',
        ...(list.groupKey ? { groupKey: list.groupKey } : {}),
        ...(search ? { q: search } : {}), ...(list.status ? { state: list.status } : {}), ...(cursor ? { cursor } : {}),
      }), 'GET', undefined, quiet);
      if (state.removed || request !== list.request) return;
      if (!cursor) list.items = new Map();
      for (const row of data) list.items.set(row.id, row);
      list.next = meta?.nextCursor;
      list.stale = false;
    } catch (_) {
      if (request === list.request) list.error = true;
    } finally {
      if (request === list.request) list.loading = false;
      if (!state.removed) m.redraw();
    }
  }

  function filterDefinitions(state, key, value) {
    const mode = state.mode;
    const list = listFor(state);
    if (list[key] === value) return;
    list[key] = value;
    list.loading = true;
    list.error = false;
    list.next = null;
    list.items = null;
    ++list.request;
    clearTimeout(list.timer);
    if (key === 'query') list.timer = setTimeout(() => loadDefinitions(state, mode, null, list), 240);
    else loadDefinitions(state, mode);
  }

  function edit(state, id = null, child = false) {
    const key = child ? `child:${id}` : id ?? state.mode;
    const open = editor => {
      state.editors.set(key, editor);
      state.editor = editor;
      state.notice = state.error = '';
      state.focus = '.ExtTasksAdmin-editor h2';
    };
    const cached = state.editors.get(key);
    const dirty = cached && isDirty(cached);
    if (dirty && (!id || child)) {
      open(cached);
      return;
    }
    const create = record => {
      const editor = { record, key, child, settingsOpen: child, subject: '', recheckPeriod: '', reason: '', awardLookup: null,
        references: { ...record.referenceTitles }, discussionTitles: new Map() };
      reset(editor);
      open(editor);
    };
    if (id) work(state, async () => {
      const { data } = await api(`/admin/tasks/${id}`).catch(error => {
        if (dirty) open(cached);
        throw error;
      });
      if (dirty) {
        cached.latest = cached.record.draftRevision === data.draftRevision ? null : data;
        if (!cached.latest) {
          cached.record = data;
          Object.assign(cached.references, data.referenceTitles);
        }
        open(cached);
      } else {
        create(child ? newChild(data, state.catalog) : data);
      }
    });
    else create(blank(state.mode, state.catalog));
  }

  function store(state, editor, record) {
    if (!editor.record.id) state.editors.delete(editor.key);
    editor.key = record.id;
    editor.record = record;
    Object.assign(editor.references, record.referenceTitles);
    state.editors.set(record.id, editor);
    const list = state.lists[record.mode];
    if (record.mode === 'claim' && state.groupTasks) state.groupTasks.stale = true;
    if ((record.state === 'archived' && list.status !== 'archived') || (list.status && list.status !== record.state)) {
      list.items?.delete(record.id);
      list.stale = true;
    } else if (list.query.trim() || list.status) {
      list.stale = true;
    } else if (list.items?.has(record.id)) {
      list.items.set(record.id, record);
    } else if (list.items) {
      list.items = new Map([[record.id, record], ...list.items]);
    }
  }

  function definitionList(state) {
    const label = modes[state.mode];
    const list = listFor(state);
    const visible = list.items ? [...list.items.values()] : [];
    const draft = state.editors.get(state.mode);
    const groupLabel = list.groupKey ? taskGroupLabel(state, list.groupKey) : '';
    const heading = m('.ExtAdmin-heading', [m('h2.ExtTasksAdmin-listHeading[tabindex="-1"]',
        state.manageGroups ? '任务组' : groupLabel ? `「${groupLabel}」的关联任务` : label),
        m('.ExtAdmin-toolbar', [
          list.groupKey ? button('返回任务组', () => {
            clearTimeout(list.timer);
            state.groupTasks = null;
            state.manageGroups = true;
            state.focus = '.ExtTasksAdmin-listHeading';
          }, state.busy) : state.mode === 'claim' && state.canManageTaskGroups ? button(state.manageGroups ? '返回任务列表' : '管理任务组', () => {
            if (!canDiscardTaskGroup(state)) return;
            state.manageGroups = !state.manageGroups;
            state.groupEditor = null;
            state.focus = '.ExtTasksAdmin-listHeading';
            if (state.manageGroups) work(state, async () => {
              const { data } = await api(taskGroupPath);
              state.taskGroups = data;
            });
            else if (list.stale) loadDefinitions(state, state.mode);
          }, state.busy) : null,
          !state.manageGroups && !list.groupKey ? button(draft && isDirty(draft) ? `继续新建${label}` : `新建${label}`,
            () => edit(state), state.busy || !state.catalog, true) : null,
        ])]);
    if (state.manageGroups) return m('.ExtAdmin-stack', [heading, taskGroupManager(state)]);
    return m('.ExtAdmin-stack', [
      heading,
      list.groupKey ? m('p.ExtAdmin-meta', '包含草稿、当前发布版和待生效发布版中的引用。') : null,
      m('.ExtAdmin-toolbar.ExtTasksAdmin-filter', [
        field(`搜索${label}`, list.query, value => filterDefinitions(state, 'query', value), { type: 'search', placeholder: '名称或 #ID', maxlength: 200 }),
        select('状态', list.status, [['', list.groupKey ? '全部状态' : '未归档'], ...Object.entries(statuses)], value => filterDefinitions(state, 'status', value)),
      ]),
      visible.length ? m('ul.ExtAdmin-list.ExtTasksAdmin-list', visible.map(item => {
        const editor = state.editors.get(item.id);
        const child = state.editors.get(`child:${item.id}`);
        return m('li.ExtAdmin-row.ExtTasksAdmin-row', { key: item.id }, [
          m('.ExtTasksAdmin-name', [m('strong', item.title),
            m('small.ExtAdmin-meta', `#${item.id} · 草稿 v${item.draftRevision}${item.definitionRevision ? ` · 发布 v${item.definitionRevision}` : ''}`)]),
          m('.ExtTasksAdmin-rowActions', [
            m('span.ExtTasksAdmin-status', { 'data-state': item.state }, statuses[item.state]),
            item.mode === 'award' && item.definitionRevision && item.state !== 'archived'
              ? button(child && isDirty(child) ? '继续新建下一级' : '添加下一级', () => edit(state, item.id, true), state.busy || !state.catalog) : null,
            button(item.state === 'archived' ? '查看' : editor && isDirty(editor) ? '继续编辑' : '编辑',
              () => edit(state, item.id), state.busy || !state.catalog),
          ]),
        ]);
      })) : !list.loading && !list.error ? m('p.ExtAdmin-panel.ExtAdmin-meta', list.query || list.status ? '没有符合条件的结果。'
        : list.groupKey ? '此分组没有关联任务。' : `还没有${label}。`) : null,
      list.loading ? m('p.ExtAdmin-meta[role=status]', '正在读取' + label + '…') : null,
      list.error ? m('.ExtAdmin-toolbar', [m('span[role=status]', '暂时无法读取' + label + '。'),
        button('重试', () => loadDefinitions(state, state.mode, list.retry))]) : null,
      list.next && !list.error ? m('div', button('加载更多', () => loadDefinitions(state, state.mode, list.next), list.loading)) : null,
    ]);
  }

  function taskSchedule(editor) {
    const draft = editor.current.draft;
    const published = editor.record.publication?.definition;
    const fixedParticipation = published && (published.participation || published.period === 'lifetime');
    return [
      published
        ? m('p', ['周期 ', m('strong', periods[draft.period])])
        : select('周期', draft.period, Object.entries(periods), value => { draft.period = value; }),
      fixedParticipation
        ? m('p', ['参与方式 ', m('strong', participation[published.participation] ?? legacyParticipation)])
        : select('参与方式', draft.participation ?? '', [
          ...(!draft.participation ? [['', legacyParticipation]] : []), ...Object.entries(participation),
        ], value => {
          if (Object.hasOwn(participation, value)) draft.participation = value;
        }),
    ];
  }

  function localDateTime(label, value, change) {
    const at = value ? new Date(value) : null;
    const local = at ? new Date(at.getTime() - at.getTimezoneOffset() * 60000).toISOString().slice(0, 19) : '';
    return field(label, local, text => {
      if (!text) change(null);
      else {
        const date = new Date(text);
        if (Number.isFinite(date.getTime())) change(date.toISOString().slice(0, 19) + 'Z');
      }
    }, { type: 'datetime-local', step: '1' });
  }

  async function saveGroupSettings(key, value) {
    const settings = JSON.stringify(value);
    await app.request({
      url: app.forum.attribute('apiUrl') + '/settings',
      method: 'POST', body: { [key]: settings }, background: true,
      errorHandler: error => {
        if (error.status === 403 && error.alert) error.alert.content = '你没有修改论坛设置的权限。';
        return false;
      },
    });
    app.data.settings[key] = settings;
  }

  async function writeTaskGroup(state, method, key, body) {
    const { data } = await api(taskGroupPath + (key ? '/' + key : ''), method, body, managementErrors);
    state.taskGroups = data.groups;
    return data.key;
  }

  const taskGroupLabel = (state, key) => state.taskGroups[key]?.name || (key === 'general' ? '常规任务' : key);
  const groupValues = editor => ({ name: editor.name.trim(), position: editor.position === '' ? null : Number(editor.position) });
  const groupDirty = editor => editor && (editor.name !== editor.saved.name || String(editor.position) !== String(editor.saved.position));
  const canDiscardTaskGroup = state => !groupDirty(state.groupEditor) || window.confirm('分组有未保存的修改。放弃这些修改？');

  function editTaskGroup(state, key) {
    if (state.groupEditor?.key === key || !canDiscardTaskGroup(state)) return;
    const group = key === null ? undefined : state.taskGroups[key];
    const saved = { name: group?.name ?? '', position: group?.position ?? '' };
    state.groupEditor = { key, ...saved, saved };
    state.focus = '.ExtTasksAdmin-groupEditor input';
  }

  function showGroupTasks(state, key) {
    if (!canDiscardTaskGroup(state)) return;
    state.groupEditor = null;
    state.manageGroups = false;
    state.groupTasks = { ...emptyList(), groupKey: key };
    state.focus = '.ExtTasksAdmin-listHeading';
    loadDefinitions(state, 'claim');
  }

  function taskGroupManager(state) {
    const editor = state.groupEditor;
    const groups = Object.entries({ ...state.taskGroups, general: state.taskGroups.general ?? {} })
      .sort(([, a], [, b]) => (a.position ?? Infinity) - (b.position ?? Infinity) || (a.name ?? '').localeCompare(b.name ?? ''));
    return [
      m('.ExtAdmin-toolbar', button('新建分组', () => editTaskGroup(state, null), state.busy, true)),
      editor ? m('form.ExtAdmin-panel.ExtAdmin-stack.ExtTasksAdmin-groupEditor', { onsubmit: event => {
        event.preventDefault();
        work(state, async () => {
          await writeTaskGroup(state, editor.key ? 'PATCH' : 'POST', editor.key, groupValues(editor));
          state.groupEditor = null;
          app.alerts.show({ type: 'success' }, '任务组已保存。');
        });
      } }, [
        grid([
          field('名称', editor.name, value => { editor.name = value; }, { maxlength: 80, required: editor.key !== 'general' }),
          field('排序', editor.position, value => { editor.position = value; }, { type: 'number', min: 0, max: 1000000 }),
        ]),
        m('.ExtAdmin-toolbar', [
          m('button.Button.Button--primary[type=submit]', { disabled: state.busy }, '保存分组'),
          button('取消', () => { if (canDiscardTaskGroup(state)) state.groupEditor = null; }, state.busy),
        ]),
      ]) : null,
      m('ul.ExtAdmin-list', groups.map(([key]) => {
        const label = taskGroupLabel(state, key);
        return m('li.ExtAdmin-row', { key }, [
          m('strong', label),
          m('.ExtTasksAdmin-rowActions', [
            m('button.Button.Button--text[type=button]', { disabled: state.busy, onclick: () => showGroupTasks(state, key) }, '关联任务'),
            button('编辑', () => editTaskGroup(state, key), state.busy),
            key === 'general' ? null : m('button.Button.Button--danger[type=button]', {
              disabled: state.busy, onclick: () => {
                const discard = state.groupEditor?.key === key && groupDirty(state.groupEditor);
                if (!window.confirm(discard ? `删除空任务组「${label}」并放弃当前修改？` : `删除空任务组「${label}」？`)) return;
                work(state, async () => {
                  await writeTaskGroup(state, 'DELETE', key);
                  if (state.groupEditor?.key === key) state.groupEditor = null;
                  app.alerts.show({ type: 'success' }, '任务组已删除。');
                });
              },
            }, '删除'),
          ]),
        ]);
      })),
    ];
  }

  function groupNameField(state, group) {
    const names = state.groupNames;
    const saved = Object.hasOwn(names, group) && typeof names[group] === 'string' ? names[group] : '';
    const label = state.groupNameDrafts.get(group) ?? saved;
    const value = label.trim();
    const valid = validGroup(group);
    return m('.ExtTasksAdmin-groupName', [
      field('分组显示名称', label, input => state.groupNameDrafts.set(group, input), { maxlength: 80, disabled: !valid }),
      button('保存组名', () => work(state, async () => {
        const updated = { ...groupNames() };
        if (value) updated[group] = value;
        else delete updated[group];
        await saveGroupSettings(groupNamesSetting, updated);
        state.groupNames = updated;
        state.groupNameDrafts.delete(group);
        app.alerts.show({ type: 'success' }, '分组名称已保存。');
      }), !valid || value === saved || state.busy),
    ]);
  }

  function taskGrouping(state, editor) {
    const draft = editor.current.draft;
    const display = draft.display ?? { groupKey: 'general', position: 0 };
    const group = display.groupKey || 'general';
    const keys = [...new Set(['general', ...Object.keys(state.taskGroups), group])];
    const label = key => taskGroupLabel(state, key);
    const setDisplay = (key, value) => { draft.display = { ...(draft.display ?? display), [key]: value }; };
    const creating = typeof editor.newTaskGroup === 'string';
    const newName = editor.newTaskGroup?.trim() ?? '';
    const usedName = keys.some(key => label(key).toLowerCase() === newName.toLowerCase());
    return [
      m('.ExtTasksAdmin-groupName', [
        select('任务组', group, keys.map(key => [key, label(key)]), value => setDisplay('groupKey', value)),
        state.canManageTaskGroups ? button(creating ? '取消新增' : '新增任务组',
          () => { editor.newTaskGroup = creating ? null : ''; }, state.busy) : null,
      ]),
      creating ? [
        m('.ExtTasksAdmin-groupName', [
          field('新组名称', editor.newTaskGroup, value => { editor.newTaskGroup = value; }, { maxlength: 80 }),
          button('创建并选用', () => work(state, async () => {
            const key = await writeTaskGroup(state, 'POST', null, { name: newName });
            setDisplay('groupKey', key);
            editor.newTaskGroup = null;
            app.alerts.show({ type: 'success' }, '任务组已创建。发布任务后应用分组。');
          }), !newName || usedName || state.busy),
        ]),
        usedName ? m('p.ExtAdmin-meta', '已有同名任务组，可从上方选择。') : null,
      ] : null,
      m('p.ExtAdmin-meta', '任务组和组内顺序随任务发布生效。'),
      field('组内排序', display.position, value => setDisplay('position', Number(value)),
        { type: 'number', min: 0, max: 1000000 }),
    ];
  }

  function settings(state, editor) {
    const draft = editor.current.draft;
    if (draft.mode === 'claim') {
      return [grid([
        localDateTime('活动开始（本机时间）', draft.startsAt, value => { draft.startsAt = value; }),
        localDateTime('活动结束（本机时间）', draft.endsAt, value => { draft.endsAt = value; }),
        field('领奖宽限（秒）', draft.claimGraceSeconds ?? 0, value => { draft.claimGraceSeconds = Number(value); }, { type: 'number', min: 0 }),
      ]), draft.timeZone ? m('p.ExtAdmin-meta', `任务统计周期使用 ${draft.timeZone}。`) : null];
    }
    const display = draft.display ?? { groupKey: 'general', position: 0 };
    const change = (name, value) => { draft.display = { ...(draft.display ?? display), [name]: value }; };
    return [grid([
      field('成就组', display.groupKey, value => change('groupKey', value), { maxlength: 80 }),
      field('排序', display.position, value => change('position', Number(value)), { type: 'number', min: 0, max: 1000000 }),
      select('图标', display.iconKey ?? '', [['', '默认'], ['award', '徽章'], ['star', '星'], ['trophy', '奖杯'],
        ['medal', '奖章'], ['pen', '笔']], value => change('iconKey', value || null)),
    ]), groupNameField(state, display.groupKey), definitionLookup('上级成就', 'award', display.parentId, editor, value => change('parentId', value),
      { groupKey: display.groupKey || 'general', clear: true })];
  }

  function recheckPeriodKey(period, value) {
    if (period === 'lifetime') return 'lifetime';
    if (!value) return '';
    const date = new Date(value + 'T00:00:00Z');
    if (date.getUTCFullYear() < 1000 || !Number.isFinite(+date) || date.toISOString().slice(0, 10) !== value) return null;
    if (period === 'week') date.setUTCDate(date.getUTCDate() - (date.getUTCDay() + 6) % 7);
    if (period === 'month') date.setUTCDate(1);
    return date.getUTCFullYear() >= 1000 ? period + ':' + date.toISOString().slice(0, 10) : null;
  }

  function userTools(state, editor) {
    const { record } = editor;
    const awardMode = record.mode === 'award';
    const path = '/admin/tasks/' + record.id;
    const subject = editor.subject.trim();
    const invalidSubject = !/^[1-9]\d*$/.test(subject);
    const disabled = state.busy || invalidSubject;
    const lookup = editor.awardLookup?.subject === subject ? editor.awardLookup : null;
    const award = lookup?.award;
    const published = record.publication?.definition;
    const rewardStates = { none: '无奖励', pending: '等待发放', paid: '奖励已发放', blocked: '奖励发放受阻', paused: '奖励暂停' };
    const periodKey = !awardMode && published ? recheckPeriodKey(published.period, editor.recheckPeriod) : '';
    const recheckHint = { day: '留空时补算今天。', week: '选择该周任意一天。留空时补算本周。',
      month: '选择该月任意一天。留空时补算本月。' };
    const checkReason = Object.hasOwn(checkReasons, editor.check?.reasonCode) ? checkReasons[editor.check.reasonCode] : '';

    return m('fieldset.ExtTasksAdmin-form', { disabled: state.busy }, [
      m(Lookup, { label: '用户', selected: editor.subjectLabel, chooseLabel: '选择用户', searchLabel: '用户名或 #ID', search: findMembers,
        select: row => {
          editor.subject = row.id;
          editor.subjectLabel = row.label;
          editor.awardLookup = editor.check = null;
          editor.reason = '';
        },
      }),
      m('.ExtAdmin-toolbar', [
        button('试算草稿', () => work(state, async () => {
          editor.check = null;
          const { data } = await api(path + '/checks', 'POST', { draftRevision: record.draftRevision, subjectId: subject });
          editor.check = data;
        }), disabled || isDirty(editor)),
        m('small.ExtAdmin-meta', isDirty(editor) ? '保存修改后可试算。' : '使用已保存的草稿 v' + record.draftRevision),
      ]),
      editor.check ? m('p[role=status]', [
        m('strong', { met: '符合条件', unmet: '尚未达成', unknown: '暂时无法判断' }[editor.check.state]),
        editor.check.progress ? ' · ' + [editor.check.progress.current, editor.check.progress.target].join(' / ')
          + ' ' + (editor.check.progress.unit ?? '') : null,
        checkReason ? ' · ' + checkReason : null,
      ]) : null,
      published && record.enabled ? m('.ExtTasksAdmin-tool', [
        !awardMode && recheckHint[published.period] ? [
          field('补算日期', editor.recheckPeriod, value => { editor.recheckPeriod = value; },
            { type: 'date', min: '1000-01-01', 'aria-describedby': 'ext-task-recheck-hint' }),
          m('small.ExtAdmin-meta#ext-task-recheck-hint', periodKey === null ? '请选择有效日期。' : recheckHint[published.period]),
        ] : null,
        button('发起补算', () => work(state, async () => {
          let definitionRevision = record.definitionRevision;
          let selectedPeriod = periodKey;
          if (!awardMode) {
            const effective = record.publication.effectivePeriodKey;
            if (!selectedPeriod || (effective && selectedPeriod < effective)) {
              const actual = (await api('/tasks/' + record.id + (selectedPeriod ? '?periodKey=' + encodeURIComponent(selectedPeriod) : ''))).data;
              selectedPeriod ||= actual.currentPeriodKey;
              definitionRevision = actual.definitionRevision;
            }
          }
          await api(path + '/rechecks', 'POST', { subjectId: subject, definitionRevision, ...(awardMode ? {} : { periodKey: selectedPeriod }) });
          app.alerts.show({ type: 'success' }, '已提交补算。');
        }), disabled || periodKey === null),
      ]) : null,
      awardMode && published ? m('.ExtTasksAdmin-tool', [
        m('.ExtAdmin-toolbar', [
          button('查看获得状态', () => work(state, async () => {
            editor.awardLookup = null;
            const { data } = await api('/achievements/' + record.id + '?subjectId=' + encodeURIComponent(subject));
            editor.awardLookup = { subject, award: data.award };
          }), disabled),
          lookup ? m('span[role=status]', award
            ? (award.status === 'awarded' ? '已认定' : '已撤销') + ' · ' + (rewardStates[award.rewardStatus] ?? '奖励状态暂不可用')
            : '未认定') : null,
        ]),
        lookup ? field('操作理由', editor.reason, value => { editor.reason = value; }, { maxlength: 1000 }) : null,
        lookup ? button(award?.status === 'awarded' ? '撤销认定' : award ? '恢复认定' : '人工认定', () => work(state, async () => {
          const awards = '/admin/achievements/' + record.id + '/awards';
          const reason = editor.reason.trim();
          const { data } = award ? await api(awards + '/' + award.id, 'PATCH', {
            expectedRevision: award.revision, status: award.status === 'awarded' ? 'revoked' : 'awarded', reason,
          }) : await api(awards, 'POST', { subjectId: subject, reason });
          editor.awardLookup = { subject, award: data };
          editor.reason = '';
          app.alerts.show({ type: 'success' }, award?.status === 'awarded' ? '已撤销成就。' : '成就已授予。');
        }), disabled || !editor.reason.trim()) : null,
      ]) : null,
    ]);
  }

  function definitionEditor(state, editor) {
    const { current, latest } = editor;
    const record = latest ?? editor.record;
    const { draft } = current;
    const label = modes[draft.mode];
    const dirty = isDirty(editor);
    const path = record.id ? '/admin/tasks/' + record.id : '/admin/tasks';
    const publication = record.publication;
    const archived = record.state === 'archived';
    const needsPublication = record.id && record.definitionRevision !== record.draftRevision;
    const needsMinimum = editor.child && anyCondition(draft.condition, condition =>
      seriesCountTypes.has(condition.typeKey) && condition.params.minimum === undefined);

    return m('.ExtTasksAdmin-editor.ExtAdmin-stack', [
      m('.ExtAdmin-heading', [
        m('h2[tabindex="-1"]', record.id ? record.draft.title : '新建' + label),
        button('返回列表', () => {
          state.editor = null;
          state.notice = state.error = '';
          state.focus = '.ExtTasksAdmin-listHeading';
          if (listFor(state).stale) loadDefinitions(state, state.mode);
        }, state.busy),
      ]),
      record.id ? m('p.ExtAdmin-meta', [
        statuses[record.state], ' · 草稿 v' + record.draftRevision,
        publication ? [
          ' · 发布 v' + record.definitionRevision,
          publication.effectivePeriodKey?.includes(':') ? ' · 适用于 ' + publication.effectivePeriodKey.split(':')[1] + ' 起的周期' : '',
          publication.policy ? ' · Lua 策略 ' + publication.policy.script + ' v' + publication.policy.version : '',
        ] : null,
      ]) : null,
      latest ? m('.ExtAdmin-panel.ExtAdmin-stack', [
        m('p[role=status]', '服务器上的草稿已有更新。当前输入已保留。'),
        m('.ExtAdmin-toolbar', button('载入服务器草稿', () => {
          if (!window.confirm('载入服务器草稿会替换当前输入。继续载入？')) return;
          store(state, editor, latest);
          editor.latest = null;
          reset(editor);
        }, state.busy)),
      ]) : null,
      m('fieldset.ExtTasksAdmin-form.ExtAdmin-stack', { disabled: state.busy || archived || Boolean(latest) }, [
        panel('基本信息', [
          field('名称', draft.title, value => { draft.title = value; }, { maxlength: 200 }),
          m('label.ExtCommunity-field', ['说明', m('textarea.FormControl', {
            rows: 2, maxlength: 10000, value: draft.description, oninput: event => { draft.description = event.target.value; },
          })]),
          draft.mode === 'claim' ? grid(taskSchedule(editor)) : toggle('自动认定', draft.autoEvaluate, value => { draft.autoEvaluate = value; }),
          draft.mode === 'claim' ? disclosure('任务分组', editor.groupingOpen, open => { editor.groupingOpen = open; },
            () => taskGrouping(state, editor)) : null,
          !record.termsLocked && (draft.mode === 'award' || draft.participation) ? disclosure(draft.mode === 'award' ? '展示设置' : '活动时间与领奖宽限',
            editor.settingsOpen, open => { editor.settingsOpen = open; }, () => settings(state, editor)) : null,
        ]),
        record.termsLocked ? m('p.ExtAdmin-meta', '这项一次性任务已生效。可以编辑名称、说明、分组和启用状态。') : null,
        m(ConditionEditor, { state, editor }),
        panel('奖励', [
          draft.rewards.map((item, index) => m('fieldset.ExtTasksAdmin-binding', [
            m('fieldset.ExtTasksAdmin-form', { disabled: record.termsLocked }, [
              rewardBinding(item, state.catalog.rewards, value => { draft.rewards[index] = value; }, state, editor),
              button('移除奖励', () => draft.rewards.splice(index, 1), state.busy),
            ]),
          ])),
          button('添加奖励', () => draft.rewards.push(choice(state.catalog.rewards[0])),
            state.busy || record.termsLocked || !state.catalog.rewards.length || draft.rewards.length >= 24),
        ]),
        m('.ExtAdmin-toolbar', [
          toggle('启用发布版', current.enabled, value => { current.enabled = value; }),
          publication ? m('small.ExtAdmin-meta', current.enabled ? '保存后立即应用启用状态。'
            : draft.mode === 'claim' ? '停用后暂停接取和达成，已达成者仍可在原期限内领奖。' : '停用后暂停新增认定。') : null,
        ]),
        m('.ExtAdmin-toolbar.ExtTasksAdmin-saveBar', [
          dirty || !record.id ? button('保存草稿', () => work(state, async () => {
            const { data } = await api(path, record.id ? 'PATCH' : 'POST',
              record.id ? { expectedDraftRevision: record.draftRevision, draft, enabled: current.enabled } : { ...draft, enabled: current.enabled },
              { ...managementErrors, fieldLabels: conditionFieldLabels });
            store(state, editor, data);
            reset(editor);
            if (data.definitionRevision !== data.draftRevision) state.focus = '.ExtTasksAdmin-saveBar .Button--primary';
            app.alerts.show({ type: 'success' }, '草稿已保存。');
          }), !dirty || !draft.title.trim() || needsMinimum || invalidCombination(draft.condition), true) : null,
          needsPublication ? button('发布草稿', () => work(state, async () => {
            const { data, meta } = await api(path + '/publications', 'POST', { draftRevision: record.draftRevision });
            store(state, editor, { ...record, publication: data, definitionRevision: data.definitionRevision,
              termsLocked: data.termsLocked, canArchive: meta?.canArchive, state: record.enabled ? 'active' : 'disabled' });
            reset(editor);
            app.alerts.show({ type: 'success' }, '草稿已发布。');
          }), dirty, !dirty) : null,
          dirty ? button('放弃修改', () => { reset(editor); state.notice = state.error = ''; }) : null,
          dirty ? m('span.ExtAdmin-meta', '有未保存修改') : null,
        ]),
      ]),
      !latest && record.id && (archived || record.canArchive || !publication) ? m('.ExtAdmin-toolbar', [
        archived || record.canArchive ? button(archived ? '恢复归档' : '归档' + label, () => work(state, async () => {
          const { data } = await api(path + '/archival', 'PUT',
            { expectedDraftRevision: record.draftRevision, archived: !archived }, managementErrors);
          store(state, editor, data);
          if (!dirty) reset(editor);
          listFor(state).stale = true;
          app.alerts.show({ type: 'success' }, archived ? '已恢复。' : '已归档。');
        }), state.busy || !archived && dirty) : null,
        !publication ? m('button.Button.Button--danger[type=button]', { disabled: state.busy, onclick: () => {
          if (!window.confirm(`删除「${record.draft.title}」的草稿？`)) return;
          work(state, async () => {
            await api(path, 'DELETE', { expectedDraftRevision: record.draftRevision }, managementErrors);
            state.editors.delete(record.id);
            state.editor = null;
            state.focus = '.ExtTasksAdmin-listHeading';
            if (state.groupTasks) state.lists[record.mode].stale = true;
            await loadDefinitions(state, state.mode);
            app.alerts.show({ type: 'success' }, '草稿已删除。');
          });
        } }, '删除草稿') : null,
      ]) : null,
      feedback(state),
      record.id && !latest ? disclosure(draft.mode === 'claim' ? '试算与补算' : '试算与认定', editor.toolsOpen,
        open => { editor.toolsOpen = open; }, () => userTools(state, editor)) : null,
    ]);
  }

  function focusHeading({ state, dom }) {
    if (!state.focus) return;
    dom.querySelector(state.focus)?.focus();
    state.focus = null;
  }

  tab('admin', 'tasks', '任务与成就', {
    oninit({ state }) {
      state.mode = 'claim';
      state.lists = { claim: emptyList(), award: emptyList() };
      state.editors = new Map();
      state.groupNames = groupNames();
      state.groupNameDrafts = new Map();
      state.taskGroups = taskGroups();
      state.loadCatalogue = () => work(state, async () => {
        const { data, meta } = await api('/admin/tasks/capabilities');
        state.catalog = data;
        state.currencies = meta?.currencies;
        state.canManageTaskGroups = meta?.canManageTaskGroups;
      });
      state.loadCatalogue();
      loadDefinitions(state, 'claim');
    },
    onremove({ state }) {
      state.removed = true;
      Object.values(state.lists).forEach(list => clearTimeout(list.timer));
      clearTimeout(state.groupTasks?.timer);
    },
    oncreate: focusHeading,
    onupdate: focusHeading,
    view({ state }) {
      return m('section.ExtTasksAdmin.ExtAdmin-page', [
        m('nav.ExtAdmin-subnav', { 'aria-label': '任务与成就' }, Object.entries(modes).map(([mode, label]) =>
          m('button.Button[type=button]', {
            key: mode, 'aria-pressed': String(state.mode === mode),
            disabled: state.busy, onclick: () => {
              if (state.mode === mode || !canDiscardTaskGroup(state)) return;
              state.mode = mode;
              state.editor = null;
              state.manageGroups = false;
              state.groupEditor = null;
              state.notice = state.error = '';
              const list = listFor(state);
              if (list.stale || !list.items && !list.loading) loadDefinitions(state, mode);
            },
          }, label))),
        !state.catalog && state.error ? m('.ExtAdmin-toolbar', [m('span[role=status]', '条件列表读取失败。'), button('重试条件列表', state.loadCatalogue)]) : null,
        state.editor ? definitionEditor(state, state.editor) : [feedback(state), definitionList(state)],
      ]);
    },
  });
})();
module.exports = {};
