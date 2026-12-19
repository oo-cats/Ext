(() => {
  'use strict';

  const { formatAmount, minorAmount } = window.ExtCommunity;
  const registry = flarum.reg;
  const core = id => registry.get('core', id);
  const whenLoaded = (id, install) => registry.onLoad('core', id, module => install(module.default ?? module));
  const isBounty = composer => !composer?.extTemplateType && window.ExtDocumentTypes?.forComposer(composer)?.typeKey === 'bounty.question';
  const summary = discussion => discussion?.attribute?.('extBounty');
  const icon = name => m('i.fas.fa-' + name, { 'aria-hidden': 'true' });
  const panelId = 'ExtBounty-settings';
  const emptyFields = () => ({ currencyId: '', amount: '', expiresAt: null, criteria: '' });
  const labels = { preview: '发布预览', collecting: '征集中', refundPending: '待退回', awarded: '已发放', refunded: '已退回' };
  const day = 86400000;
  const minute = 60000;
  const cards = new Map();
  const clockOffsets = new WeakMap();
  let timer;

  const request = (path, method = 'GET', body) => app.request({
    url: app.forum.attribute('apiUrl') + '/ext' + path, method, background: true,
    errorHandler() {}, ...(body === undefined ? {} : { body }),
  }).then(result => result.data);
  const button = (text, onclick, attrs = {}) => m('button.Button[type=button]', { onclick, ...attrs }, text);
  const amountLabel = ({ amount, currency }) => formatAmount(amount, currency.scale) + ' ' + currency.name;
  const dateFormat = new Intl.DateTimeFormat('zh-CN', { dateStyle: 'medium', timeStyle: 'short' });
  const dateLabel = time => dateFormat.format(Date.parse(time));
  const timeView = time => m('time', { datetime: time }, dateLabel(time));
  function localDateTime(timestamp) {
    if (!Number.isFinite(timestamp)) return '';
    const date = new Date(timestamp);
    return new Date(timestamp - date.getTimezoneOffset() * minute).toISOString().slice(0, 16);
  }
  const codeOf = error => error?.response?.errors?.[0]?.code;
  const errorLabel = error => ({
    insufficient_funds: '可用余额不足，请调整悬赏金额。',
    currency_unavailable: '此标签组合的悬赏币种已变更，请重新选择。',
    document_type_changed: '标签对应的帖子类型已变化，请重新确认。',
    idempotency_conflict: '本次内容与上一次提交不同，请先核对发布结果。',
    bounty_unavailable: '目前无法发布悬赏，请确认权限及可用币种。',
    bounty_creation_disabled: '此标签组合暂未开放新悬赏。',
    bounty_amount_out_of_range: '金额超出当前允许范围，请核对悬赏设置。',
    bounty_requires_immediate_publication: '此讨论需要审核，请选择允许即时发布悬赏的标签。',
    bounty_closed: '这笔悬赏已结束，请查看首帖状态。',
    bounty_deadline_out_of_range: '截止时间已过或超出可设置范围，请重新填写。',
    bounty_changed: '悬赏状态已更新，请重新确认。',
    reply_changed: '回复已编辑，请重新查看后再确认。',
    bounty_reply_ineligible: '此回复已无法参与悬赏。',
    bounty_reply_unavailable: '此回复暂时无法访问。',
    revision_conflict: '悬赏状态已更新，请重新确认。',
    permission_denied: '你目前没有这项权限。',
  })[codeOf(error)] ?? '暂时未能完成操作，请重试。';

  function remaining(bounty) {
    if (!clockOffsets.has(bounty)) {
      const server = Date.parse(bounty.serverNow);
      clockOffsets.set(bounty, Number.isFinite(server) ? server - Date.now() : 0);
    }
    return Date.parse(bounty.expiresAt) - Date.now() - clockOffsets.get(bounty);
  }

  function phaseOf(bounty) {
    if (bounty.status !== 'open') return bounty.status;
    return bounty.phase === 'refundPending' || remaining(bounty) <= 0 ? 'refundPending' : 'collecting';
  }

  function updateSummary(discussion, bounty) {
    if ((summary(discussion)?.revision ?? 0) > bounty.revision) return;
    discussion.pushAttributes({ extBounty: bounty });
    refreshCards();
  }

  function eligible(post, bounty) {
    return bounty?.canAward && phaseOf(bounty) === 'collecting'
      && post.number() > 1 && !post.isHidden() && post.attribute('isApproved') !== false
      && post.user() && post.user().id() !== app.session.user?.id()
      && post.createdAt()?.getTime() < Date.parse(bounty.expiresAt);
  }

  function formState(component) {
    return component.extBountyForm ??= {};
  }

  function fieldsOf(component) {
    return component.composer.fields.extBounty ??= emptyFields();
  }

  function tagKey(component) {
    const ids = new Set((component.composer.fields.tags ?? []).map(tag => String(tag.id())));
    return [...ids].sort((left, right) => left.length - right.length || left.localeCompare(right)).join(',');
  }

  function currentOptions(component) {
    const options = formState(component).options;
    return options?.tags === tagKey(component) ? options : null;
  }

  function choice(component) {
    const fields = fieldsOf(component);
    return currentOptions(component)?.policy?.currencies.find(currency => currency.id === fields.currencyId);
  }

  async function loadBalances(component, refresh = false) {
    const form = formState(component);
    if (form.balanceLoading || (form.balances && !refresh)) return;
    form.balanceLoading = true;
    form.balanceError = false;
    try {
      form.balances = (await request('/wallet/balances')).reduce((balances, row) =>
        balances.set(row.currency.id, row.amount), new Map());
    } catch {
      form.balanceError = true;
    } finally {
      form.balanceLoading = false;
      m.redraw();
    }
  }

  async function loadOptions(component) {
    const form = formState(component);
    const tags = tagKey(component);
    if (!tags || (form.options?.tags === tags && form.options.loading)) return;
    const options = form.options = { tags, loading: true };
    try {
      const policy = await request('/bounties/options?tagIds=' + encodeURIComponent(tags));
      if (currentOptions(component) !== options || composerForms.get(component.composer.body) !== component) return;
      options.policy = policy;
      const fields = fieldsOf(component);
      if (!fields.currencyId) fields.currencyId = policy.currencies[0]?.id ?? '';
      if (policy.enabled && policy.canCreate && policy.currencies.length) {
        loadBalances(component);
      }
    } catch {
      options.error = true;
    } finally {
      options.loading = false;
      m.redraw();
    }
  }

  function limitError(amount, currency, balance) {
    if (amount === null || !currency) return '';
    const units = BigInt(amount);
    if (currency.max != null && units > BigInt(currency.max)) {
      return '金额超过上限 ' + amountLabel({ amount: currency.max, currency }) + '。';
    }
    if (balance != null && units > BigInt(balance)) return '余额不足，最多可填 ' + amountLabel({ amount: balance, currency }) + '。';
    return '';
  }

  function validate(component) {
    const form = formState(component);
    const options = currentOptions(component);
    const fields = fieldsOf(component);
    const currency = choice(component);
    const amount = currency ? minorAmount(fields.amount, currency.scale) : null;
    const balance = currency && form.balances?.get(currency.id);
    if (!component.composer.fields.content().trim()) {
      return { error: '请在正文写明需要解决的问题。' };
    }
    if (!options || options.loading) return { error: '正在读取悬赏设置，请稍等。' };
    if (options.error) return { error: '请先重试读取悬赏设置。' };
    if (!options.policy?.canCreate) return { error: '你目前没有发起悬赏的权限。' };
    if (!options.policy.enabled || !options.policy.currencies.length) return { error: '暂时没有可用于悬赏的币种。' };
    if (!currency) return { error: '请选择可用的币种。', field: 'currency' };
    if (amount === null) return { error: '请输入有效金额，精度须符合币种规则。', field: 'amount' };
    const expiresAt = fields.expiresAt ?? options.policy.defaultExpiresAt;
    const deadline = Date.parse(expiresAt);
    const now = Date.now();
    if (!Number.isFinite(deadline)) return { error: '请填写有效的截止日期和时间。', field: 'expiresAt' };
    if (deadline <= now || deadline > now + options.policy.maxDays * day) {
      return { error: '截止时间须在未来 ' + options.policy.maxDays + ' 天内。', field: 'expiresAt' };
    }
    if (Array.from(fields.criteria.trim()).length > 300) return { error: '采纳标准最多 300 字。', field: 'criteria' };
    if (form.balanceLoading || form.balanceError || balance == null) return { error: '请先读取当前余额。' };
    const exceeded = limitError(amount, currency, balance);
    if (exceeded) return { error: exceeded, field: 'amount' };
    return { currencyId: fields.currencyId, amount, expiresAt, criteria: fields.criteria.trim() };
  }

  const storageKey = () => 'ExtBounty-publish:' + app.session.user?.id();
  const composerForms = new WeakMap();

  function publishRequestId() {
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 15) | 64;
    bytes[8] = (bytes[8] & 63) | 128;
    const hex = Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');
    return [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-');
  }
  function readAttempt() {
    try {
      return JSON.parse(sessionStorage.getItem(storageKey()) ?? 'null');
    } catch {
      return null;
    }
  }

  function writeAttempt(attempt) {
    try {
      if (attempt) sessionStorage.setItem(storageKey(), JSON.stringify(attempt));
      else sessionStorage.removeItem(storageKey());
    } catch {
      // The active composer still keeps the attempt when browser storage is unavailable.
    }
  }

  function snapshot(component) {
    const fields = component.composer.fields;
    const bounty = fieldsOf(component);
    return {
      title: component.title(),
      content: fields.content(),
      tagIds: fields.tags?.map(tag => tag.id()).sort() ?? [],
      fields: { ...bounty, expiresAt: bounty.expiresAt ?? currentOptions(component)?.policy?.defaultExpiresAt },
    };
  }

  function clearAttempt(component) {
    const form = formState(component);
    if (readAttempt()?.id === form.attempt?.id) writeAttempt(null);
    form.attempt = null;
    form.checkMissing = false;
  }

  async function verifyPublish(component) {
    const form = formState(component);
    if (form.checking || component.loading || !form.attempt) return;
    const user = app.session.user, attempt = form.attempt;
    const draft = window.ExtDrafts?.submission(component.composer.fields);
    form.error = '';
    form.checkMissing = false;
    form.checking = true;
    try {
      const { discussionId, slug } = await request('/bounties/publish-requests/' + encodeURIComponent(attempt.id));
      if (user !== app.session.user || composerForms.get(app.composer.body) !== component || form.attempt !== attempt) return;
      clearAttempt(component);
      if (discussionId) {
        // A recovered request may belong to a previous discussion. Its receipt
        // must never close a different draft or erase edits made while checking.
        if (!draft?.current() || !isBounty(component.composer) || component.composer.editor?.composing
            || window.ExtImagePaste?.pending(component.composer)
            || JSON.stringify(snapshot(component)) !== JSON.stringify(attempt.snapshot)) {
          app.alerts.show({ type: 'success' }, '上次悬赏已发布并完成托管，当前编辑内容已保留。');
          return;
        }
        app.alerts.show({ type: 'success' }, '悬赏已发布并完成托管。');
        component.composer.hide();
        app.discussions.refresh();
        m.route.set(app.route('discussion', { id: slug || discussionId }));
      } else {
        form.recovered = true;
        form.notice = '此前的悬赏已发布。该讨论当前不可访问，可在钱包查看托管流水。';
      }
    } catch (error) {
      form.checkMissing = Number(error.status) === 404;
      form.error = form.checkMissing ? '尚未查到上次发布的悬赏。可重试发布。' : '暂时无法核对发布结果，请重试。';
    } finally {
      form.checking = false;
      m.redraw();
    }
  }

  async function restoreAttempt(component) {
    const form = formState(component);
    const composer = component.composer;
    if (!form.attempt || form.checking || component.loading) return;
    const { snapshot: submitted } = form.attempt;
    const before = window.ExtDrafts?.submission(composer.fields);
    if ((component.title() || composer.fields.content()) &&
      (component.title() !== submitted.title || composer.fields.content() !== submitted.content) &&
      !window.confirm('恢复上次提交会替换编辑器中的当前标题和正文。是否继续？')) return;
    form.checking = true;
    try {
      await app.tagList?.load(['parent']);
      const tags = submitted.tagIds.map(id => app.store.getById('tags', id));
      if (composerForms.get(composer.body) !== component) return;
      if (!before?.current() || window.ExtDrafts.submission(composer.fields)?.sent !== before.sent
          || composer.editor?.composing || window.ExtImagePaste?.pending(composer)) {
        form.error = '编辑内容已变化或仍有图片待插入，请核对后再恢复。';
        return;
      }
      if (tags.some(tag => !tag) || !composer.editor) {
        form.error = '无法恢复上次提交的内容。请检查标签后重新打开编辑器。';
        return;
      }
      component.title(submitted.title);
      composer.fields.tags = tags;
      composer.fields.extBounty = { ...submitted.fields };
      if (submitted.fields.criteria) form.detailsOpen = true;
      composer.editor.insertBetween(0, composer.fields.content().length, submitted.content, false);
      form.error = '';
      form.notice = '已恢复上次提交的内容。请核对后发布。';
    } catch {
      form.error = '暂时无法恢复上次提交的内容，请重试。';
    } finally {
      form.checking = false;
      m.redraw();
    }
  }

  function settings(component) {
    const state = formState(component);
    const fields = fieldsOf(component);
    const syncOptions = () => {
      if (currentOptions(component)) return;
      if (state.options && !state.attempt) {
        state.error = '';
        state.errorField = null;
      }
      loadOptions(component);
    };
    const options = currentOptions(component);
    const error = options || state.attempt ? state.error : null;
    const errorField = error ? state.errorField : null;
    const policy = options?.policy;
    const currency = choice(component);
    const amount = currency ? minorAmount(fields.amount, currency.scale) : null;
    const available = currency && !state.balanceLoading && !state.balanceError ? state.balances?.get(currency.id) : null;
    const cap = currency?.max;
    const exceeded = limitError(amount, currency, available);
    const canUse = policy?.enabled && policy.canCreate && policy.currencies.length;
    const selectCurrency = canUse && (policy.currencies.length > 1 || !currency);
    const feedback = error ? m('p.ExtBounty-feedback[role=alert]#ExtBounty-error', error) : null;
    const fieldAttrs = key => {
      const descriptions = [
        errorField === key && 'ExtBounty-error',
        key === 'amount' && currency && !selectCurrency && 'ExtBounty-amount-unit',
        key === 'amount' && cap != null && 'ExtBounty-limit',
        key === 'amount' && available != null && 'ExtBounty-available',
        key === 'amount' && exceeded && errorField !== 'amount' && 'ExtBounty-exceeded',
        key === 'expiresAt' && 'ExtBounty-deadline-note',
      ].filter(Boolean);
      return { id: 'ExtBounty-' + key,
        'aria-invalid': errorField === key || (key === 'amount' && exceeded) ? 'true' : null,
        'aria-describedby': descriptions.join(' ') || null,
      };
    };
    const change = (name, value) => {
      fields[name] = value;
      if (!state.attempt) state.error = '';
      state.errorField = null;
    };
    const input = (name, key, spec) => m('input.FormControl', {
      ...fieldAttrs(key), type: 'text', value: fields[name], disabled: component.loading,
      oninput: event => change(name, event.currentTarget.value), ...spec,
    });
    const now = Date.now();
    const expiresAt = fields.expiresAt ?? policy?.defaultExpiresAt;
    const deadlineValue = state.invalidDeadline?.fields === fields
      ? state.invalidDeadline.value : localDateTime(Date.parse(expiresAt));

    return m('section.ExtBounty-composer', { id: panelId, 'aria-label': '悬赏设置', oncreate: syncOptions, onupdate: syncOptions }, [
      !options || options.loading ? m('p.ExtBounty-note[role=status]', '正在读取悬赏设置…') : null,
      policy && !canUse ? m('p', policy.canCreate ? '暂时没有可用于悬赏的币种。' : '你目前没有发起悬赏的权限。') : null,
      canUse ? [
        m('div.ExtBounty-amountRow', [
          m('label.ExtBounty-amountLabel[for=ExtBounty-amount]', [icon('coins'), '赏金']),
          m('div.ExtBounty-amountControls', [
            input('amount', 'amount', {
              inputmode: currency?.scale === 0 ? 'numeric' : 'decimal', maxlength: 28, autocomplete: 'off', placeholder: '输入金额',
            }),
            selectCurrency ? m('select.FormControl', {
              ...fieldAttrs('currency'), value: fields.currencyId, disabled: component.loading,
              'aria-label': '悬赏币种',
              onchange: event => change('currencyId', event.currentTarget.value),
            }, [
              currency ? null : m('option', { value: fields.currencyId, disabled: true }, fields.currencyId ? '原币种不可用' : '选择币种'),
              policy.currencies.map(item => m('option', { key: item.id, value: item.id }, item.name)),
            ]) : m('span.ExtBounty-amountUnit#ExtBounty-amount-unit', currency.name),
          ]),
        ]),
        state.balanceLoading ? m('p.ExtBounty-note[role=status]', '正在读取余额…') : null,
        cap != null || available != null ? m('dl.ExtBounty-balances', [
          available != null ? m('div#ExtBounty-available', [m('dt', '可用余额'), m('dd', amountLabel({ amount: available, currency }))]) : null,
          cap != null ? m('div#ExtBounty-limit', [m('dt', '悬赏上限'), m('dd', amountLabel({ amount: cap, currency }))]) : null,
        ]) : null,
        errorField === 'amount' ? feedback : exceeded ? m('p.ExtBounty-feedback#ExtBounty-exceeded[role=status]', exceeded) : null,
        m('label.ExtBounty-field.ExtBounty-deadline', [
          m('span', '悬赏截止'),
          m('input.FormControl[type=datetime-local]', {
            ...fieldAttrs('expiresAt'), value: deadlineValue, disabled: component.loading,
            min: localDateTime((Math.floor(now / minute) + 1) * minute),
            max: localDateTime(now + policy.maxDays * day),
            oninput: ({ currentTarget }) => {
              const value = currentTarget.value;
              const timestamp = Date.parse(value);
              const valid = value && localDateTime(timestamp) === value;
              state.invalidDeadline = value && !valid ? { fields, value } : null;
              change('expiresAt', valid ? new Date(timestamp).toISOString().slice(0, 19) + 'Z' : '');
            },
          }),
        ]),
        m('p.ExtBounty-note#ExtBounty-deadline-note', '可设置未来 ' + policy.maxDays + ' 天内的时间。截止前可发奖，逾期未发放会原路退回。'),
        m('details.ExtBounty-details', {
          open: state.detailsOpen ?? Boolean(fields.criteria),
          ontoggle: event => {
            event.redraw = false;
            state.detailsOpen = event.currentTarget.open;
          },
        }, [
          m('summary', '采纳标准（可选）'),
          m('div.ExtBounty-field', [
            m('textarea.FormControl[aria-label=采纳标准]', {
              ...fieldAttrs('criteria'), value: fields.criteria, maxlength: 300, rows: 2,
              disabled: component.loading, oninput: event => change('criteria', event.currentTarget.value),
            }),
          ]),
        ]),
      ] : null,
      options?.error || (canUse && state.balanceError) ? m('div.ExtBounty-retry', [
        m('span.ExtBounty-feedback[role=alert]', options?.error ? '未能读取悬赏设置。' : '未能读取当前余额。'),
        button('重试', () => {
          if (options?.error) loadOptions(component);
          else loadBalances(component, true);
        }, { className: 'Button--link', disabled: state.balanceLoading || options?.loading }),
      ]) : null,
      errorField !== 'amount' ? feedback : null,
      state.notice ? m('p.ExtBounty-note[role=status]', state.notice) : null,
      recoveryActions(component, true),
    ]);
  }

  function recoveryActions(component, hasSubmitAction = false) {
    const state = formState(component);
    if (!state.attempt || component.loading || (hasSubmitAction && !state.checkMissing)) return null;
    return m('div.ExtBounty-recovery', [
      button(state.checking ? '正在核对…' : '核对上次发布', () => verifyPublish(component), { disabled: state.checking }),
      state.checkMissing && JSON.stringify(snapshot(component)) !== JSON.stringify(state.attempt.snapshot)
        ? button('恢复上次提交', () => restoreAttempt(component), { disabled: state.checking }) : null,
    ]);
  }

  function cardView(bounty, discussion, preview = false) {
    const phase = preview ? 'preview' : phaseOf(bounty);
    const winner = bounty.winner;
    const active = phase === 'collecting';
    return m('section.ExtBounty-card', { 'aria-label': '悬赏', 'data-phase': phase }, [
      m('div.ExtBounty-cardTop', [
        m('div.ExtBounty-cardAmount', [icon('coins'), m('strong', amountLabel(bounty)), active ? m('span', '已托管') : null]),
        m('span.ExtBounty-status', labels[phase]),
      ]),
      bounty.criteria ? m('p.ExtBounty-cardCriteria', [m('strong', '采纳标准'), bounty.criteria]) : null,
      (active || preview) && bounty.expiresAt ? m('div.ExtBounty-dates', ['悬赏截止 ', timeView(bounty.expiresAt)]) : null,
      phase === 'refundPending' ? m('p.ExtBounty-note', '悬赏已截止，赏金将原路退回。') : null,
      phase === 'awarded' && winner && discussion ? m(core('common/components/Link'), {
        className: 'Button Button--link ExtBounty-winnerLink',
        href: app.route.discussion(discussion, winner.number),
      }, ['获奖回复 #', winner.number, icon('arrow-right')]) : null,
    ]);
  }

  function queuePhaseRefresh() {
    clearTimeout(timer);
    let after = Infinity;
    for (const [root, card] of cards) {
      if (!root.isConnected) {
        cards.delete(root);
        continue;
      }
      const bounty = summary(card.discussion);
      if (!bounty || bounty.status !== 'open') continue;
      const ms = remaining(bounty);
      if (ms > 0) after = Math.min(after, ms);
    }
    if (Number.isFinite(after)) timer = setTimeout(() => {
      refreshCards();
      m.redraw();
    }, Math.min(after + 20, 0x7fffffff));
  }

  function drawCard(card, bounty) {
    const signature = JSON.stringify([card.preview, card.preview ? null : phaseOf(bounty), bounty]);
    if (signature === card.signature) return;
    card.signature = signature;
    m.render(card.mount, cardView(bounty, card.discussion, card.preview));
  }

  function refreshCards() {
    for (const [root, card] of cards) {
      if (!root.isConnected || !root.contains(card.mount)) cards.delete(root);
      else if (summary(card.discussion)) drawCard(card, summary(card.discussion));
    }
    queuePhaseRefresh();
  }

  function decorate({ root, preview, composer, postId }) {
    const post = postId ? app.store.getById('posts', String(postId)) : composer?.body?.attrs.post;
    const discussion = post?.discussion();
    let bounty = post?.number() === 1 ? summary(discussion) : null;
    const isDraft = preview && !post && isBounty(composer);
    const component = isDraft ? composerForms.get(composer.body) : null;
    let issue = null;
    if (component) {
      const checked = validate(component);
      issue = checked.error;
      bounty = checked.error ? null : { ...checked, currency: choice(component) };
    }
    let card = cards.get(root);
    if (post?.isHidden?.() || (!bounty && !issue)) {
      if (!card) return;
      m.render(card.mount, null);
      card.mount.remove();
      cards.delete(root);
      queuePhaseRefresh();
      return;
    }
    if (card?.mount.parentNode !== root) {
      const mount = document.createElement('div');
      mount.className = 'ExtBounty-cardMount';
      root.prepend(mount);
      card = { mount, discussion, preview: isDraft };
      cards.set(root, card);
    }
    if (issue) {
      card.signature = null;
      m.render(card.mount, m('p.ExtBounty-feedback[role=alert]', issue));
    } else drawCard(card, bounty);
    queuePhaseRefresh();
  }

  document.addEventListener('ext:render-content', event => decorate(event.detail));
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden) {
      refreshCards();
      m.redraw();
    }
  });

  function replyExcerpt(post) {
    const template = document.createElement('template');
    template.innerHTML = post.contentHtml();
    const text = template.content.textContent.trim().replace(/\s+/g, ' ');
    const characters = Array.from(text);
    return characters.length > 200 ? characters.slice(0, 200).join('') + '…' : text;
  }

  app.initializers.add('local-ext-bounty-forum', () => {
    const { extend, override } = core('common/extend');
    const Modal = core('common/components/Modal');

    class AwardModal extends Modal {
      oninit(vnode) {
        super.oninit(vnode);
        this.post = this.attrs.post;
        this.discussion = this.post.discussion();
        this.bounty = summary(this.discussion);
        this.hash = this.post.attribute('extPostActivity')?.contentHash;
        this.excerpt = replyExcerpt(this.post);
      }

      className() { return 'ExtBounty-awardModal'; }
      title() { return '采纳回复'; }

      async readReply() {
        this.loading = true;
        try {
          await app.store.find('posts', this.post.id(), {}, { background: true });
          this.hash = this.post.attribute('extPostActivity')?.contentHash;
          this.excerpt = replyExcerpt(this.post);
          this.stale = false;
          this.error = '';
        } catch (error) {
          this.error = errorLabel(error);
        } finally {
          this.loaded();
        }
      }

      async award() {
        if (this.loading || this.stale || !this.hash || !eligible(this.post, this.bounty)) return;
        this.loading = true;
        this.error = '';
        try {
          const bounty = await request('/bounties/' + this.bounty.id + '/award', 'POST', {
            replyId: this.post.id(), expectedRevision: this.bounty.revision, replyContentHash: this.hash,
          });
          updateSummary(this.discussion, bounty);
          this.completed = true;
          this.hide();
          app.alerts.show({ type: 'success' }, '赏金已发放。');
        } catch (error) {
          this.error = errorLabel(error);
          this.stale = codeOf(error) === 'reply_changed';
          if (Number(error.status) === 409 && !this.stale) {
            try {
              this.bounty = await request('/bounties/' + this.bounty.id);
              updateSummary(this.discussion, this.bounty);
            } catch {
              // Show the original write error if the record is now inaccessible.
            }
          }
        } finally {
          this.loaded();
        }
      }

      content() {
        const canAward = eligible(this.post, this.bounty);
        return m('form.Modal-body.ExtBounty-awardBody', { onsubmit: event => { event.preventDefault(); this.award(); } }, [
          m('div.ExtBounty-awardSummary', [
            m('div.ExtBounty-awardAmount', [icon('coins'), m('strong', amountLabel(this.bounty))]),
            m('p.ExtBounty-awardRecipient', [m('strong', this.post.user()?.displayName()), ' · 回复 #', this.post.number()]),
          ]),
          m('blockquote.ExtBounty-excerpt', this.excerpt || '此回复无可显示的文字。'),
          m('p.ExtBounty-note', '发放后赏金会立即到账。'),
          this.error ? m('p.ExtBounty-feedback[role=alert]', this.error) : null,
          m('.ExtBounty-awardActions', [
            button('取消', () => this.hide(), { disabled: this.loading }),
            this.stale || (!this.hash && canAward) ? button('重新查看回复', () => this.readReply(), { disabled: this.loading, className: 'Button--primary' })
              : m('button.Button.Button--primary[type=submit]', {
                disabled: this.loading || !canAward,
              }, this.loading ? '正在发放…' : '发放赏金'),
          ]),
        ]);
      }

      onremove(vnode) {
        super.onremove?.(vnode);
        if (this.completed) requestAnimationFrame(() => {
          document.querySelector('[data-ext-bounty-winner="' + CSS.escape(this.post.id()) + '"]')?.focus({ preventScroll: true });
        });
      }
    }

    whenLoaded('forum/components/DiscussionComposer', Composer => {
      const prototype = Composer.prototype;
      extend(prototype, 'oninit', function () {
        composerForms.set(this.composer.body, this);
        this.extBountySubmitLabel = this.attrs.submitLabel;
        formState(this).attempt = readAttempt();
      });
      extend(prototype, 'headerItems', function (items) {
        if (isBounty(this.composer)) items.add('ext-bounty-fields', settings(this), 2);
        else if (formState(this).attempt || formState(this).recovered) {
          const form = formState(this);
          items.add('ext-bounty-fields', m('section.ExtBounty-composer', { 'aria-label': '悬赏发布结果' }, [
            form.attempt ? m('strong', '有一笔悬赏待核对。') : null,
            form.error ? m('p.ExtBounty-feedback[role=alert]', form.error) : null,
            form.notice ? m('p.ExtBounty-note[role=status]', form.notice) : null,
            recoveryActions(this),
          ]), 2);
        }
      });
      override(prototype, 'view', function (original) {
        const form = formState(this);
        const label = isBounty(this.composer)
          ? (form.checking ? '正在核对…' : form.attempt && !form.checkMissing ? '核对上次发布' : '发布并托管')
          : this.extBountySubmitLabel;
        const originalLabel = this.attrs.submitLabel;
        this.attrs.submitLabel = label ?? originalLabel;
        try {
          return original();
        } finally {
          this.attrs.submitLabel = originalLabel;
        }
      });
      extend(prototype, 'data', function (data) {
        const form = formState(this);
        if (isBounty(this.composer) && form.attempt) data.extDocumentFields = {
          ...form.attempt.request, createRequestId: form.attempt.id,
        };
      });
      override(prototype, 'hasChanges', function (original) {
        const fields = isBounty(this.composer) && fieldsOf(this);
        return Boolean(fields && (fields.amount || fields.expiresAt || fields.criteria)) || original();
      });
      override(prototype, 'onsubmit', function (original, ...args) {
        if (!isBounty(this.composer)) return original(...args);
        const form = formState(this);
        if (this.loading || form.checking || form.recovered) return;
        if (form.attempt && !form.checkMissing) return verifyPublish(this);
        if (form.attempt && JSON.stringify(snapshot(this)) !== JSON.stringify(form.attempt.snapshot)) {
          form.error = '内容已变化。请先点「恢复上次提交」，再点「发布并托管」。';
          return;
        }
        if (!form.attempt) {
          const { error, field, ...request } = validate(this);
          form.error = error;
          form.errorField = field;
          if (error) {
            if (field) {
              const input = document.getElementById('ExtBounty-' + field);
              const details = input?.closest('details');
              if (details) details.open = form.detailsOpen = true;
              input?.focus();
            }
            return;
          }
          form.attempt = { id: publishRequestId(), request, snapshot: snapshot(this) };
          writeAttempt(form.attempt);
        }
        form.checkMissing = false;
        form.error = '';
        return original(...args);
      });
      extend(prototype, 'loaded', function (_, error) {
        const form = formState(this);
        if (!form.attempt || !error) return;
        const status = Number(error.status);
        const code = codeOf(error);
        if (status === 429) {
          form.error = '发帖太快。请稍等片刻，再点「核对上次发布」。';
        } else if (status >= 400 && status < 500 && code !== 'idempotency_conflict') {
          clearAttempt(this);
          form.error = errorLabel(error);
          if (code === 'bounty_deadline_out_of_range') form.errorField = 'expiresAt';
          if (code === 'insufficient_funds') loadBalances(this, true);
          else if (['currency_unavailable', 'bounty_amount_out_of_range', 'bounty_creation_disabled'].includes(code)) loadOptions(this);
        } else {
          form.error = '暂时无法确认是否发布成功。请先核对上次发布。';
        }
        m.redraw();
      });
    });

    whenLoaded('common/components/TextEditor', TextEditor => {
      extend(TextEditor.prototype, 'controlItems', function (items) {
        const { composer, submitLabel } = this.attrs;
        if (!composer?.body || composer.body.attrs.post || !isBounty(composer) || !items.has('submit')) return;
        const { attrs } = items.get('submit');
        const form = composerForms.get(composer.body)?.extBountyForm;
        const className = String(attrs.className).replace(/\bButton--icon\b/g, '').trim() + ' ExtBounty-submit';
        items.setContent('submit', m(core('common/components/Button'), {
          ...attrs, className, disabled: attrs.disabled || form?.checking || form?.recovered,
          'aria-label': submitLabel, title: submitLabel, 'data-ext-keep-label': true,
        }, m('span.ExtBounty-submitLabel', submitLabel)));
      });
    });

    const Model = core('common/Model');
    override(Model.prototype, 'pushData', function (original, data) {
      const incoming = data?.attributes?.extBounty;
      const current = incoming && this.attribute('extBounty');
      if (!current || incoming.id !== current.id) return original(data);
      // A list response can arrive after the detail or settlement response.
      const bounty = incoming.revision === current.revision ? { ...current, ...incoming }
        : incoming.revision < current.revision ? current : incoming;
      return original({ ...data, attributes: { ...data.attributes, extBounty: bounty } });
    });

    extend(Model.prototype, 'save', function (promise, data) {
      const id = data?.extDocumentFields?.createRequestId;
      if (!id || this.data.type !== 'discussions' || typeof promise?.then !== 'function') return;
      promise.then(() => { if (readAttempt()?.id === id) writeAttempt(null); }, () => {});
    });

    whenLoaded('forum/components/DiscussionListItem', Item => {
      extend(Item.prototype, 'infoItems', function (items) {
        const bounty = summary(this.attrs.discussion);
        if (!bounty?.currency) return;
        const phase = phaseOf(bounty);
        const label = phase === 'collecting' ? '悬赏 ' + amountLabel(bounty) : labels[phase];
        items.add('ext-bounty', m('span.ExtBounty-listLabel', { 'data-phase': phase }, [icon('coins'), label]), 15);
      });
    });

    whenLoaded('forum/components/CommentPost', Comment => {
      extend(Comment.prototype, 'oninit', function () {
        this.subtree.check(() => {
          const bounty = summary(this.attrs.post.discussion());
          return bounty ? bounty.revision + ':' + phaseOf(bounty) : '';
        });
      });
      extend(Comment.prototype, 'onremove', function (_, vnode) {
        const root = vnode.dom.querySelector('.Post-body');
        if (cards.delete(root)) queuePhaseRefresh();
      });
      extend(Comment.prototype, 'actionItems', function (items) {
        const post = this.attrs.post;
        const bounty = summary(post.discussion());
        if (!bounty || post.isHidden()) return;
        if (bounty.winner?.id === post.id()) {
          items.add('ext-bounty-winner', m('span.ExtBounty-winner', {
            tabindex: '-1', 'data-ext-bounty-winner': post.id(),
          }, [icon('check'), '获奖回复']), 5);
        } else if (eligible(post, bounty)) {
          items.add('ext-bounty-award', button([icon('coins'), '采纳回复'], event => {
            event.currentTarget.focus({ preventScroll: true });
            app.modal.show(AwardModal, { post });
          }, { className: 'Button--link ExtBounty-awardButton' }), 5);
        }
      });
    });
    whenLoaded('forum/components/ComposerPostPreview', Preview => {
      extend(Preview.prototype, 'onupdate', function (_, vnode) {
        decorate({ root: vnode.dom, preview: true, composer: this.attrs.composer });
      });
      extend(Preview.prototype, 'onremove', function (_, vnode) {
        if (cards.delete(vnode.dom)) queuePhaseRefresh();
      });
    });

    whenLoaded('forum/components/Notification', Notification => {
      app.notificationComponents.extBountyAward = class extends Notification {
        icon() { return 'fas fa-coins'; }
        href() {
          const notice = this.attrs.notification;
          const post = notice.subject();
          const discussion = post?.discussion?.();
          if (discussion && !post.isHidden()) return app.route.discussion(discussion, post.number());
          const transactionId = notice.content()?.transactionId;
          return app.route('ext.wallet', transactionId ? { transactionId } : {});
        }
        content() {
          const amount = this.attrs.notification.content()?.amount;
          return amount ? '你的回复获选 · ' + amount : '你的回复获选，赏金已到账。';
        }
        excerpt() { return null; }
      };
    });
    whenLoaded('forum/components/NotificationGrid', Grid => {
      extend(Grid.prototype, 'notificationTypes', function (types) {
        types.add('extBountyAward', { name: 'extBountyAward', icon: 'fas fa-coins', label: '我的回复获得悬赏' });
      });
    });
  });
})();

module.exports = {};
