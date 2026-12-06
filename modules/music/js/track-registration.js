(() => {
  'use strict';

  app.initializers.add('local-ext-track-registration', () => {
    const Modal = flarum.reg.get('core', 'common/components/Modal');
    const { api, button, field, work } = window.ExtCommunity;

    async function details(ids) {
      const { items } = await api('/music/library?kind=track&ids=' + ids.join(','));
      return new Map(items.map(item => [item.id, item]));
    }

    class TrackInfo extends Modal {
      oninit(vnode) {
        super.oninit(vnode);
        const { name, filename, track } = this.attrs.file;
        this.filename = name || filename || '音频附件';
        if (track === undefined) this.load();
        else this.setTrack(track);
      }

      className() { return 'ExtMusic-trackRegistration'; }
      title() { return '曲目资料'; }

      setTrack(track) {
        this.track = track;
        this.trackTitle = track?.title ?? Array.from(this.filename).slice(0, 120).join('');
        this.artist = track?.artist ?? '';
      }

      load() {
        return work(this, async () => {
          const { id } = this.attrs.file;
          this.setTrack((await details([id])).get(id) ?? null);
        });
      }

      changes() {
        const title = this.trackTitle.trim();
        const artist = this.artist.trim();
        const fields = {};
        if (title !== this.track?.title) fields.title = title;
        if (artist !== this.track?.artist) fields.artist = artist;
        return fields;
      }

      save(event) {
        event.preventDefault();
        const fields = this.changes();
        if (!this.trackTitle.trim() || !Object.keys(fields).length) return;
        return work(this, async () => {
          const { id } = this.attrs.file;
          const existing = this.track;
          const track = existing ? await api('/music/tracks/' + id, 'PATCH', fields)
            : await api('/music/tracks', 'POST', { attachmentId: id, ...fields });
          this.attrs.onSaved(track);
          document.dispatchEvent(new CustomEvent('ext:music-track-updated', { detail: track }));
          if (!existing && (track.title !== fields.title || track.artist !== fields.artist)) {
            this.track = track;
            this.error = '曲目资料已在其他页面保存。可再次点击保存应用当前修改。';
          } else {
            this.hide();
          }
        });
      }

      remove() {
        return work(this, async () => {
          const { id } = this.attrs.file;
          try {
            await api('/music/tracks/' + id, 'DELETE');
          } catch (error) {
            if (error?.response?.errors?.[0]?.code !== 'music_track_in_playlist') throw error;
            this.error = '这首曲目仍在歌单中。移出歌单后再清除资料。';
            return;
          }
          this.attrs.onSaved(null);
          this.hide();
        });
      }

      content() {
        const ready = this.track !== undefined;
        return m('.Modal-body', [
          m('p.ExtMusic-registrationFile', this.filename),
          this.error ? m('p.ExtMusic-error[role=alert]', this.error) : null,
          ready ? m('form.ExtMusic-author-form', { onsubmit: event => this.save(event) }, [
            field('曲名', this.trackTitle, value => { this.trackTitle = value; }, { name: 'title', maxlength: 120, required: true, readonly: this.busy }),
            field('艺人', this.artist, value => { this.artist = value; }, { name: 'artist', maxlength: 120, readonly: this.busy }),
            m('.ExtMusic-registrationActions', [
              m('button.Button.Button--primary[type=submit]', {
                disabled: this.busy || !this.trackTitle.trim() || !Object.keys(this.changes()).length,
              }, '保存'),
              this.track ? m('button.Button.Button--link[type=button]', {
                disabled: this.busy, onclick: () => this.remove(),
              }, '清除资料') : null,
            ]),
          ]) : this.busy ? m('p[role=status]', '正在读取曲目…') : button('重试', () => this.load()),
        ]);
      }
    }

    app.extMusicTracks = {
      details,
      edit: (file, onSaved) => app.modal.show(TrackInfo, { file, onSaved }),
      preview(file) {
        document.dispatchEvent(new CustomEvent('ext:preview-music', { detail: {
          id: file.id, title: file.track?.title ?? file.name ?? file.filename ?? '音频附件',
          artist: file.track?.artist ?? '', streamUrl: file.url,
        } }));
      },
      async folderPlaylists() {
        const { data } = await api('/music/folder-playlists');
        return new Map(data.map(item => [item.folderId, item]));
      },
      async folderTracks(id) {
        return (await api('/music/folders/' + id + '/tracks')).items;
      },
    };
  });
})();

module.exports = {};
