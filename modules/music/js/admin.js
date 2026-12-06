(() => {
  'use strict';

  const { api, button, tab } = window.ExtCommunity;
  const settingsPath = '/admin/music/player';
  const errors = {
    fieldLabels: { '/mode': '列表来源', '/playlistId': '指定歌单' },
    messages: { music_playlist_unavailable: '这个歌单已不可用，请选择一张已发布的歌单。' },
  };
  const modes = [['empty', '留空'], ['random', '全站随机'], ['playlist', '指定歌单']];

  const PlayerSettings = {
    oninit() {
      this.query = '';
      this.searchId = 0;
      this.load();
    },

    onremove() {
      this.removed = true;
      clearTimeout(this.searchTimer);
    },

    apply(data) {
      this.saved = data;
      this.mode = data.mode;
      this.playlist = data.playlist;
      if (this.mode === 'playlist' && !this.playlists && !this.searching) this.search();
    },

    async load() {
      if (this.loading) return;
      this.loading = true;
      try {
        const { data } = await api(settingsPath);
        if (!this.removed) this.apply(data);
      } catch (error) {
        if (!this.removed && !error?.alert) app.alerts.show({ type: 'error' }, '无法读取播放器设置，请重试。');
      } finally {
        this.loading = false;
        if (!this.removed) m.redraw();
      }
    },

    search(delay = 0, append = false) {
      clearTimeout(this.searchTimer);
      const id = ++this.searchId;
      this.searching = true;
      this.searchFailed = false;
      if (!append) {
        this.playlists = [];
        this.next = null;
      }
      this.searchTimer = setTimeout(async () => {
        const params = new URLSearchParams({ kind: 'playlist' });
        if (this.query.trim()) params.set('q', this.query.trim());
        if (append && this.next) params.set('after', this.next);
        const current = () => !this.removed && id === this.searchId;
        try {
          const { items, next } = await api('/music/library?' + params, 'GET', undefined, { showError: current });
          if (!current()) return;
          this.playlists = append ? [...this.playlists, ...items] : items;
          this.next = next;
        } catch (error) {
          if (!current()) return;
          this.searchFailed = true;
          if (!error?.alert) app.alerts.show({ type: 'error' }, '无法读取歌单，请重试。');
        } finally {
          if (current()) {
            this.searching = false;
            m.redraw();
          }
        }
      }, delay);
    },

    canSave() {
      const playlistId = this.mode === 'playlist' ? this.playlist?.id : null;
      return !this.saving && (this.mode !== 'playlist' || Boolean(playlistId))
        && (this.mode !== this.saved.mode || playlistId !== this.saved.playlistId);
    },

    async save(event) {
      event.preventDefault();
      if (!this.canSave()) return;
      const body = { mode: this.mode };
      if (this.mode === 'playlist') body.playlistId = this.playlist.id;
      this.saving = true;
      try {
        const { data } = await api(settingsPath, 'PUT', body, errors);
        if (!this.removed) this.apply(data);
        app.alerts.show({ type: 'success' }, '播放器设置已保存。');
      } catch (error) {
        if (!error?.alert) app.alerts.show({ type: 'error' }, '无法保存播放器设置，请重试。');
      } finally {
        this.saving = false;
        if (!this.removed) m.redraw();
      }
    },

    playlistField() {
      const items = this.playlists ?? [];
      const choices = this.playlist && !items.some(item => item.id === this.playlist.id) ? [this.playlist, ...items] : items;
      const options = [['', '请选择歌单'], ...choices.map(item => [item.id, `${item.title} · #${item.id}`])];
      return [
        m('label.ExtCommunity-field', ['搜索歌单', m('input.FormControl[type=search]', {
          value: this.query, maxlength: 200, disabled: this.saving,
          oninput: event => { this.query = event.target.value; this.search(250); },
        })]),
        m('label.ExtCommunity-field', ['指定歌单', m('select.FormControl', {
          value: this.playlist?.id ?? '', disabled: this.saving || !choices.length,
          onchange: event => { this.playlist = choices.find(item => item.id === event.target.value) ?? null; },
        }, options.map(([id, text]) => m('option', { key: id, value: id }, text)))]),
        this.saved.playlistId && !this.saved.playlist && !this.playlist ? m('p.ExtAdmin-meta', '已保存的歌单不可用，请重新选择。') : null,
        this.searching ? m('p.ExtAdmin-meta[role=status]', '正在读取歌单…') : null,
        !this.searching && !this.searchFailed && !items.length ? m('p.ExtAdmin-meta', '没有找到已发布的歌单。') : null,
        this.searchFailed || this.next ? button(this.searchFailed ? '重试' : '加载更多', () => this.search(0, Boolean(this.next)),
          this.searching || this.saving) : null,
      ];
    },

    view() {
      return m('section.ExtAdmin-page.ExtMusicAdmin', [
        m('.ExtAdmin-heading', m('h2', '播放器')),
        !this.saved ? m('section.ExtAdmin-panel', [
          m('h3', '初始音乐列表'),
          this.loading ? m('p[role=status]', '正在读取播放器设置…') : button('重新读取', () => this.load()),
        ]) : m('form.ExtAdmin-panel', { onsubmit: event => this.save(event) }, [
            m('.ExtAdmin-heading', [
              m('h3', '初始音乐列表'),
              m('button.Button.Button--primary[type=submit]', { disabled: !this.canSave() }, this.saving ? '正在保存…' : '保存初始列表'),
            ]),
            m('label.ExtCommunity-field', ['列表来源', m('select.FormControl', {
              value: this.mode, disabled: this.saving,
              onchange: event => {
                this.mode = event.target.value;
                if (this.mode === 'playlist' && !this.playlists) this.search();
              },
            }, modes.map(([id, text]) => m('option', { key: id, value: id }, text)))]),
            this.mode === 'playlist' ? this.playlistField() : null,
            this.mode === 'random' ? m('p.ExtAdmin-meta', '从读者有权播放的已分享曲目中随机取最多 200 首。') : null,
            this.mode === 'playlist' ? m('p.ExtAdmin-meta', '有权查看此歌单的读者会按发布顺序载入曲目。') : null,
          ]),
      ]);
    },
  };

  tab('admin', 'music', '播放器', PlayerSettings);
})();

module.exports = {};
