(() => {
  'use strict';
  const apiRoot = () => app.forum.attribute('apiUrl');
  const messages = {
    resize_requires_reset: '请归档当前版本再修改尺寸',
    board_revision_conflict: '画板已更新，请刷新后重试',
    settings_revision_conflict: '设置已更新，请刷新后重试',
    period_changed: '画板已换版，请刷新后重试',
    period_rollover_due: '画板正在自动换版，请刷新后重试',
    layer_unavailable: '该图层已移除，请刷新图层列表',
    danmaku_unavailable: '这条弹幕已不可用，请刷新列表',
    danmaku_withdrawn: '作者已撤回这条弹幕',
  };
  const api = (path, method = 'GET', body) => app.request({
    url: apiRoot() + '/ext/admin/canvas/boards' + path, method, body,
    errorHandler: error => window.ExtCommunity.requestError(error, { messages }),
  });
  const button = (label, onclick, disabled = false) => m('button.Button', { type: 'button', onclick, disabled }, label);
  const versionName = period => '第 ' + period.number + ' 版';
  const renderName = state => ({ ready: '已生成', pending: '生成中', failed: '生成失败' })[state] ?? '待生成';
  const visibilityNames = { visible: '可见', hidden: '已隐藏', withdrawn: '已撤回' };
  const displayTime = (date, zone) => new Date(date).toLocaleString(undefined, zone ? { timeZone: zone } : undefined);

  function nextBoundary({ mode, timezone }) {
    if (mode === 'manual') return null;
    const format = new Intl.DateTimeFormat('sv-SE', {
      year: 'numeric', month: '2-digit', day: '2-digit', timeZone: timezone || 'UTC',
    });
    const boundary = new Date(format.format(new Date()) + 'T00:00:00Z');
    if (mode === 'weekly') {
      boundary.setUTCDate(boundary.getUTCDate() + ((8 - boundary.getUTCDay()) % 7 || 7));
    } else {
      boundary.setUTCMonth(boundary.getUTCMonth() + 1, 1);
    }
    const target = boundary.toISOString().slice(0, 10);
    const minute = 60000;
    const center = boundary.valueOf() / minute;
    let first = center - 1440;
    let last = center + 1440;
    while (first < last) {
      const middle = Math.floor((first + last) / 2);
      if (format.format(middle * minute) < target) first = middle + 1;
      else last = middle;
    }
    return new Date(first * minute);
  }

  app.initializers.add('local-ext-canvas-admin', () => {
    class CanvasAdmin {
      oninit() {
        this.tab = 'settings';
        this.danmakuFilters = { periodId: '', seq: '', author: '', visibility: '' };
        this.load();
      }

      load() {
        return this.run(async () => {
          const { data } = await api('');
          if (!data.length) return;
          this.path = '/' + data[0].id;
          await this.refresh();
        });
      }

      async refresh() {
        const [settings, periods, render, session] = await Promise.all([
          api(this.path + '/settings'), api(this.path + '/periods'), api(this.path + '/render-status'), api(this.path + '/session-status'),
        ]);
        const oldCurrent = this.current?.periodId;
        const selectedIds = [this.selectedPeriod, this.danmaku?.filters.periodId, this.danmakuFilters.periodId];
        const selected = this.periods?.filter(period => selectedIds.includes(period.periodId)) ?? [];
        this.settings = settings.data;
        this.schedule = { mode: 'manual', timezone: 'UTC', ...this.settings.periodSchedule };
        this.savedSchedule = { ...this.schedule };
        this.current = periods.meta.current;
        this.periods = periods.data;
        this.periodCursor = periods.meta.nextCursor;
        this.session = session.data;
        this.render = render.data;
        if (!this.selectedPeriod || this.selectedPeriod === oldCurrent) this.selectedPeriod = this.current.periodId;
        if (!this.danmakuFilters.periodId) this.danmakuFilters.periodId = this.current.periodId;
        for (const period of selected) {
          if (!this.periods.some(entry => entry.periodId === period.periodId)) this.periods.push(period);
        }
        await this.refreshLayers();
        if (this.tab === 'danmaku') await this.loadDanmaku();
      }

      layerPath() {
        return '/periods/' + this.selectedPeriod + '/layers';
      }

      async refreshLayers(more = false) {
        const query = new URLSearchParams({ limit: 20 });
        if (more) {
          query.set('cursor', this.layerPage.nextCursor);
          query.set('version', this.layerPage.version ?? this.layerPage.headRevision);
        }
        const layers = await api(this.path + this.layerPath() + '?' + query);
        this.layers = more ? [...this.layers, ...layers.data] : layers.data;
        this.layerPage = layers.meta;
      }

      async run(action) {
        if (this.busy) return;
        this.busy = true;
        this.failed = false;
        try { await action(); } catch (error) {
          this.failed = true;
          if (!error?.alert) app.alerts.show({ type: 'error' }, '画板操作失败，请重试。');
        } finally {
          this.busy = false;
          m.redraw();
        }
      }

      input(label, key, type = 'text') {
        const s = this.settings;
        return m('label.Form-group', [m('span', label), m('input.FormControl', { type, value: s[key],
          oninput: e => { s[key] = type === 'number' ? e.target.valueAsNumber : e.target.value; } })]);
      }

      select(label, value, options, update) {
        return m('label.Form-group', [m('span', label), m('select.FormControl', { value, onchange: event => update(event.target.value) },
          Object.entries(options).map(([value, title]) => m('option', { value }, title)))]);
      }

      toggle(label, checked, update) {
        return m('label.ExtCanvas-adminToggle', [m('input[type=checkbox]', { checked, onchange: e => update(e.target.checked) }), label]);
      }

      jsonWrite(path, method, body) {
        return this.run(async () => {
          await api(this.path + path, method, { requestId: crypto.randomUUID(), ...body });
          await this.refresh();
        });
      }

      saveSettings() {
        const s = this.settings;
        const keys = ['enabled', 'title', 'width', 'height', 'displayOn', 'background',
          'maxEditors', 'danmakuEnabled', 'danmakuOrder', 'danmakuDensity'];
        const settings = Object.fromEntries(keys.map(key => [key, s[key]]));
        settings.periodSchedule = this.schedule;
        this.jsonWrite('/settings', 'PATCH', { expectedSettingsRevision: s.settingsRevision, settings });
      }

      schedulePreview() {
        if (this.schedule.mode === 'manual') return '手动换版';
        try {
          if (this.schedule.mode === this.savedSchedule.mode && this.schedule.timezone === this.savedSchedule.timezone
            && this.settings.nextRolloverAt) {
            return '下次自动换版 ' + displayTime(this.settings.nextRolloverAt, this.schedule.timezone);
          }
          return '预计首次自动换版 ' + displayTime(nextBoundary(this.schedule), this.schedule.timezone);
        } catch (_) { return '请输入有效的时区，例如 Asia/Shanghai'; }
      }

      versionManagement() {
        const current = this.current;
        return m('section.ExtAdmin-panel.ExtCanvas-adminSection', [
          m('h3', '历史版本'),
          button('归档并开启新版本', () => {
            if (!window.confirm('归档' + versionName(current) + '的正式图层和弹幕？未发布草稿会清理，新版本从空画板开始。')) return;
            this.jsonWrite('/actions/archive', 'POST', { expectedPeriodId: current.periodId, expectedHeadRevision: this.settings.headRevision });
          }, this.busy),
          this.periods.length ? m('ul.ExtAdmin-list', this.periods.map(period => m('li.ExtCanvas-adminPeriod', { key: period.periodId }, [
            m('strong', versionName(period)),
            m('.ExtAdmin-meta', period.layerCount + ' 层 · 已发送 ' + period.danmakuSeq + ' 条弹幕 · ' + renderName(period.renderState)),
            m('.ExtAdmin-meta', displayTime(period.openedAt) + ' 至 ' + displayTime(period.closedAt)),
          ]))) : m('p.ExtCanvas-adminEmpty', '还没有历史版本'),
          this.periodCursor && button('更多版本', () => this.morePeriods(), this.busy),
        ]);
      }

      morePeriods() {
        return this.run(async () => {
          const { data, meta } = await api(this.path + '/periods?cursor=' + encodeURIComponent(this.periodCursor));
          const byPeriod = new Map(this.periods.map(period => [period.periodId, period]));
          for (const period of data) byPeriod.set(period.periodId, period);
          this.periods = [...byPeriod.values()];
          this.periodCursor = meta.nextCursor;
        });
      }

      danmakuPath(periodId) {
        return this.path + '/periods/' + periodId + '/danmaku';
      }

      async loadDanmaku(
        filters = this.danmaku?.filters ?? { ...this.danmakuFilters },
        cursors = this.danmaku?.cursors ?? [null],
        focus = false,
      ) {
        const { periodId, ...fields } = filters;
        const query = new URLSearchParams(Object.entries(fields).filter(([, value]) => value));
        const cursor = cursors.at(-1);
        if (cursor) query.set('cursor', cursor);
        this.danmakuRetry = null;
        try {
          const { data, meta } = await api(this.danmakuPath(periodId) + '?' + query);
          this.danmaku = { filters, cursors, rows: data, nextCursor: meta.nextCursor };
          this.moderation = null;
          if (focus) this.danmakuFocus = { scroll: true };
        } catch (error) {
          this.danmakuRetry = () => this.loadDanmaku(filters, cursors, focus);
          throw error;
        }
      }

      filterDanmaku(event) {
        event.preventDefault();
        this.run(() => this.loadDanmaku({ ...this.danmakuFilters }, [null]));
      }

      get danmakuPeriodPending() {
        return this.danmaku && this.danmakuFilters.periodId !== this.danmaku.filters.periodId;
      }

      moderateDanmaku(event, row) {
        event.preventDefault();
        const page = this.danmaku;
        const index = page?.rows.indexOf(row) ?? -1;
        if (this.danmakuPeriodPending || index < 0 || this.moderation?.id !== row.id) return;
        const reason = this.moderation.reason.trim();
        if (!reason) return;
        const visible = row.visibility === 'hidden';
        this.run(async () => {
          const { filters, rows } = page;
          const { data } = await api(this.danmakuPath(filters.periodId) + '/' + row.seq + '/moderation', 'PUT', { visible, reason });
          if (!filters.visibility || data.visibility === filters.visibility) {
            rows[index] = { ...row, visibility: data.visibility, lastAction: { reason: data.reason } };
          } else {
            rows.splice(index, 1);
          }
          this.moderation = null;
          this.danmakuFocus = { seq: (rows[index] ?? rows[index - 1])?.seq };
          app.alerts.show({ type: 'success' }, data.visibility === 'visible' ? '弹幕已恢复。' : '弹幕已隐藏。');
        });
      }

      danmakuManagement() {
        const versions = [this.current, ...this.periods];
        const page = this.danmaku;
        const appliedPeriod = versions.find(period => period.periodId === page?.filters.periodId);
        const periodLabel = period => versionName(period) + (period.periodId === this.current.periodId ? '（当前）' : '');
        const moderationDisabled = this.busy || this.danmakuPeriodPending;
        const pageNumber = page?.cursors.length ?? 1;
        const filterField = (label, key) => m('label.Form-group', [label, m('input.FormControl', {
          inputmode: 'numeric', pattern: '[1-9][0-9]*', maxlength: 19, value: this.danmakuFilters[key],
          oninput: event => { this.danmakuFilters[key] = event.target.value.trim(); },
        })]);
        return m('section.ExtAdmin-panel.ExtCanvas-adminSection', { onupdate: ({ dom }) => {
          const focus = this.danmakuFocus;
          if (!focus) return;
          this.danmakuFocus = null;
          const row = focus.seq && dom.querySelector('[data-seq="' + focus.seq + '"]');
          (row?.querySelector('button') || row || dom.querySelector('h3')).focus({ preventScroll: !focus.scroll });
        } }, [
          m('.ExtAdmin-heading', [m('h3[tabindex=-1]', '弹幕管理'), this.periodCursor && button('更多版本', () => this.morePeriods(), this.busy)]),
          m('form', { onsubmit: event => this.filterDanmaku(event) }, m('fieldset.ExtCanvas-danmakuFilters', { disabled: this.busy }, [
            m('label.Form-group', ['版本', m('select.FormControl', {
              value: this.danmakuFilters.periodId, onchange: event => {
                this.danmakuFilters.periodId = event.target.value;
                this.danmakuRetry = null;
              },
            }, versions.map(period => m('option', { key: period.periodId, value: period.periodId },
              periodLabel(period))))]),
            filterField('弹幕序号', 'seq'),
            filterField('作者 ID', 'author'),
            this.select('状态', this.danmakuFilters.visibility, { '': '全部', ...visibilityNames }, value => {
              this.danmakuFilters.visibility = value;
            }),
            m('button.Button[type=submit]', { disabled: this.busy }, '筛选'),
          ])),
          page && m('p.ExtAdmin-toolbar.ExtAdmin-meta.ExtCanvas-danmakuScope[role=status]', [
            m('strong', '正在查看' + (appliedPeriod ? periodLabel(appliedPeriod) : '版本 #' + page.filters.periodId)),
            this.danmakuPeriodPending && m('span', '点击「筛选」切换版本后，即可隐藏或恢复弹幕。'),
          ]),
          page?.rows.length ? m('ul.ExtAdmin-list', page.rows.map(row => {
            const editing = this.moderation?.id === row.id;
            const action = row.visibility === 'hidden' ? '恢复' : '隐藏';
            return m('li.ExtCanvas-adminDanmaku[tabindex=-1]', { key: row.id, 'data-seq': row.seq }, [
              m('.ExtCanvas-adminDanmakuRow', [
                m('div', [
                  m('p', row.text),
                  m('.ExtAdmin-meta', [
                    '#' + row.seq, row.author?.displayName ?? '发送者不可用',
                    row.authorId && '用户 #' + row.authorId, displayTime(row.sentAt), visibilityNames[row.visibility],
                  ].filter(Boolean).join(' · ')),
                  row.lastAction?.reason && m('.ExtAdmin-meta', '处置原因 · ' + row.lastAction.reason),
                ]),
                row.visibility !== 'withdrawn' && !editing && button(action, () => {
                  if (!this.busy && !this.danmakuPeriodPending && this.danmaku === page) {
                    this.moderation = { id: row.id, reason: '' };
                  }
                }, moderationDisabled),
              ]),
              editing && m('form.ExtCanvas-danmakuReason', { onsubmit: event => this.moderateDanmaku(event, row) }, [
                m('label.Form-group', [action + '原因', m('input.FormControl', {
                  value: this.moderation.reason, maxlength: 240, required: true, disabled: moderationDisabled,
                  oninput: event => { this.moderation.reason = event.target.value; },
                  oncreate: ({ dom }) => dom.focus(),
                })]),
                m('button.Button.Button--primary[type=submit]', { disabled: moderationDisabled || !this.moderation.reason.trim() }, '确认' + action),
                button('取消', () => { this.moderation = null; }, this.busy),
              ]),
            ]);
          })) : page && m('p.ExtCanvas-adminEmpty', pageNumber > 1 || page.nextCursor
            ? '本页没有符合条件的弹幕。' : '该版本没有符合条件的弹幕。'),
          this.busy && !page && m('p[role=status]', '正在读取弹幕…'),
          this.danmakuRetry && button('重新读取', () => this.run(this.danmakuRetry), this.busy),
          page && (pageNumber > 1 || page.nextCursor) && m('nav.ExtAdmin-toolbar[aria-label=弹幕分页]', [
            button('上一页', () => this.run(() => this.loadDanmaku(page.filters, page.cursors.slice(0, -1), true)), this.busy || pageNumber === 1),
            m('span.ExtAdmin-meta[role=status]', '第 ' + pageNumber + ' 页'),
            button('下一页', () => this.run(() => this.loadDanmaku(page.filters, [...page.cursors, page.nextCursor], true)), this.busy || !page.nextCursor),
          ]),
        ]);
      }

      layerManagement() {
        const versions = [this.current, ...this.periods];
        const selected = versions.find(period => period.periodId === this.selectedPeriod);
        const options = Object.fromEntries(versions.map(period => [
          period.periodId, versionName(period) + (period.periodId === this.current.periodId ? '（当前）' : ''),
        ]));
        return m('section.ExtAdmin-panel.ExtCanvas-adminSection.ExtCanvas-manageLayers', [
          m('h3', '图层管理'),
          m('label.Form-group', ['查看版本图层', m('select.FormControl', { value: this.selectedPeriod, disabled: this.busy,
            onchange: event => {
              this.selectedPeriod = event.target.value;
              this.layers = [];
              this.layerPage = {};
              this.run(() => this.refreshLayers());
            },
          }, versions.map(period => m('option', { value: period.periodId }, options[period.periodId])))]),
          m('ul.ExtAdmin-list', (this.layers ?? []).map(layer => m('li.ExtCanvas-managedLayer', { key: layer.layerId }, [
            m('.ExtCanvas-adminLayerInfo', [
              layer.thumbnail && m('img', { src: apiRoot() + '/' + layer.thumbnail, alt: '', loading: 'lazy', width: 84, height: 42 }),
              m('div', [m('strong', layer.author ?? '原作者不可用'),
                m('.ExtAdmin-meta', '图层 #' + layer.layerId + ' · ' + layer.strokeCount + ' 笔 · ' + layer.stickerCount + ' 张贴纸 · ♥ ' + layer.count)]),
            ]),
            m('button.Button.Button--danger', { type: 'button', disabled: this.busy, onclick: () => {
              const warning = this.selectedPeriod === this.current.periodId ? '该图层的未发布草稿也会清理。' : '';
              if (window.confirm('从' + versionName(selected) + '移除图层 ' + layer.layerId + '？' + warning)) {
                this.jsonWrite(this.layerPath() + '/' + layer.layerId, 'DELETE',
                  { expectedHeadRevision: this.layerPage.version ?? this.layerPage.headRevision });
              }
            } }, '移除图层'),
          ]))),
          !this.layers?.length && m('p.ExtCanvas-adminEmpty', this.busy ? '正在读取图层…' : '该版本还没有已发布图层'),
          this.layerPage?.nextCursor && button('更多图层', () => this.run(() => this.refreshLayers(true)), this.busy),
        ]);
      }

      settingsView() {
        const s = this.settings;
        return m('.ExtCanvas-adminColumns', [
          m('section.ExtAdmin-panel.ExtCanvas-adminSection', [
            m('.ExtAdmin-heading', [m('h3', '展示与背景'), this.toggle('启用画板', s.enabled, value => { s.enabled = value; })]),
            this.input('标题', 'title'),
            m('.ExtCanvas-adminFieldGrid', [this.input('宽度', 'width', 'number'), this.input('高度', 'height', 'number')]),
            m('fieldset.ExtCanvas-adminChoices', [m('legend', '显示位置'),
              m('.ExtAdmin-toolbar', Object.entries({ home: '首页', discussions: '全部主题', tags: '标签列表' }).map(([id, label]) =>
                this.toggle(label, s.displayOn.includes(id), checked => {
                  s.displayOn = checked ? [...s.displayOn, id] : s.displayOn.filter(item => item !== id);
                }))),
            ]),
            m('.ExtCanvas-adminFieldGrid', [
              m('label.Form-group', ['背景色', m('input.ExtCanvas-adminColor[type=color]', { value: s.background.color,
                oninput: e => { s.background.color = e.target.value; } })]),
              this.select('背景布局', s.background.layout, { cover: '铺满', contain: '完整显示' }, value => { s.background.layout = value; }),
            ]),
            m('label.Form-group', ['背景图片的附件 ID', m('input.FormControl', { value: s.background.attachmentId ?? '',
              oninput: e => { s.background.attachmentId = e.target.value || null; } })]),
          ]),
          m('.ExtAdmin-stack', [
            m('section.ExtAdmin-panel.ExtCanvas-adminSection', [
              m('h3', '绘画与弹幕'),
              this.input('最多同时绘画人数', 'maxEditors', 'number'),
              this.toggle('启用弹幕', s.danmakuEnabled, value => { s.danmakuEnabled = value; }),
              m('.ExtCanvas-adminFieldGrid', [
                this.select('播放密度', s.danmakuDensity ?? 'medium', { low: '低', medium: '中', high: '高' }, value => { s.danmakuDensity = value; }),
                this.select('播放顺序', s.danmakuOrder ?? 'newest',
                  { newest: '从新到旧', oldest: '从旧到新', random: '随机' }, value => { s.danmakuOrder = value; }),
              ]),
            ]),
            m('section.ExtAdmin-panel.ExtCanvas-adminSection', [
              m('h3', '换版计划'),
              m('.ExtCanvas-adminFieldGrid', [
                this.select('换版计划', this.schedule.mode, { manual: '手动', weekly: '每周一 00:00', monthly: '每月 1 日 00:00' },
                  value => { this.schedule.mode = value; }),
                this.schedule.mode !== 'manual' && m('label.Form-group', ['时区', m('input.FormControl', {
                  value: this.schedule.timezone, placeholder: 'Asia/Shanghai', oninput: e => { this.schedule.timezone = e.target.value; },
                })]),
              ]),
              this.schedule.mode !== 'manual' && m('p.ExtAdmin-meta[role=status]', this.schedulePreview()),
            ]),
          ]),
        ]);
      }

      seatsView() {
        return this.session.seats.length > 0 && m('section.ExtAdmin-panel.ExtCanvas-adminSection', [
          m('h3', '编辑席位'),
          m('ul.ExtAdmin-list', this.session.seats.map(seat => m('li.ExtAdmin-row', { key: seat.leaseId }, [
            '用户 ' + seat.userId + ' · 图层 ' + seat.layerId,
            button('释放席位', () => this.jsonWrite('/actions/unlock', 'POST',
              { leaseId: seat.leaseId, leaseRevision: seat.leaseRevision }), this.busy),
          ]))),
        ]);
      }

      view() {
        const current = this.current;
        if (!this.settings || !current) {
          if (this.failed) return button('重试加载画板设置', () => this.load());
          return m('p[role=status]', this.busy ? '正在加载画板设置…' : '还没有可管理的画板。');
        }
        return m('section.ExtAdmin-page.ExtCanvas-admin', [
          m('.ExtAdmin-heading', [m('h2', '画板'), m('.ExtAdmin-toolbar', [
            button('刷新状态', () => this.run(() => this.refresh()), this.busy),
            this.tab === 'settings' && m('button.Button.Button--primary[type=button]', {
              onclick: () => this.saveSettings(), disabled: this.busy,
            }, '保存设置'),
          ])]),
          m('.ExtCanvas-adminOverview', [m('strong', versionName(current)),
            m('span', (current.headLayerCount ?? current.layerCount) + ' 层图层'), m('span', '已发送 ' + current.danmakuSeq + ' 条弹幕'),
            m('span', this.session.seats.length + ' 个编辑席位'), m('span[role=status]', '预览' + renderName(this.render.state)),
          ]),
          m('nav.ExtAdmin-subnav', { 'aria-label': '画板管理' }, [['settings', '设置'], ['layers', '版本与图层'], ['danmaku', '弹幕']].map(([id, label]) =>
            m('button.Button[type=button]', { key: id, disabled: this.busy, 'aria-pressed': String(id === this.tab), onclick: () => {
              this.tab = id;
              if (id === 'danmaku' && !this.danmaku) this.run(() => this.loadDanmaku());
            } }, label))),
          this.tab === 'settings' ? this.settingsView() : this.tab === 'danmaku' ? this.danmakuManagement()
            : [m('.ExtCanvas-adminColumns', [this.layerManagement(), this.versionManagement()]), this.seatsView()],
        ]);
      }
    }
    window.ExtCommunity.tab('admin', 'canvas', '画板', CanvasAdmin);
    for (const [label, permission, group, icon] of [
      ['画板绘画', 'draw', 'start', 'paint-brush'],
      ['画板点赞', 'like', 'reply', 'heart'],
      ['发送画板弹幕', 'danmaku', 'reply', 'comment'],
      ['管理画板', 'manage', 'moderate', 'layer-group'],
    ]) app.registry.registerPermission({ icon: 'fas fa-' + icon, label, permission: 'local-ext.canvas.' + permission }, group);
  });
})();
