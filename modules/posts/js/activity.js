(() => {
  'use strict';

  const { api, button, field, select, formatAmount, minorAmount } = window.ExtCommunity;
  const pendingTips = new Map();
  const errorCode = error => error?.response?.errors?.[0]?.code;
  const errorMessage = error => ({
    content_changed: '正文已更新，请先查看最新正文。',
    post_not_found: '此帖目前无法访问。',
    cannot_rate_post: '你当前没有这条帖子的评分权限。',
    cannot_tip_post: '你当前没有这条帖子的打赏权限。',
    insufficient_funds: '可用余额不足。',
    currency_unavailable: '该币种目前不可用。',
    idempotency_conflict: '请先查看钱包流水，确认上次打赏是否成功。',
  })[errorCode(error)] ?? '请求失败，请重试。';

  app.initializers.add('local-ext-post-activity', () => {
    const reg = flarum.reg;
    const { extend } = reg.get('core', 'common/extend');
    const Button = reg.get('core', 'common/components/Button');
    const Modal = reg.get('core', 'common/components/Modal');
    const extractText = reg.get('core', 'common/utils/extractText');

    const attachmentReports = new WeakMap();
    const Dropdown = reg.get('core', 'common/components/Dropdown');
    function reportOptions(post) {
      if (!app.session.user || !window.extOperations) return null;
      const html = post.contentHtml() ?? '';
      let cached = attachmentReports.get(post);
      if (!cached || html !== cached.html) {
        const ids = new Map();
        if (html.includes('/ext/attachments/')) {
          for (const match of html.matchAll(/\/ext\/attachments\/(images|documents|audio)\/([a-f0-9]{32})\b/g)) {
            ids.set(match[2], { images: '图片', documents: '文件', audio: '音频' }[match[1]]);
          }
        }
        attachmentReports.set(post, cached = { html, ids });
      }
      const styleId = post.attribute('extPostTheme')?.versionId;
      if (!styleId && !cached.ids.size) return null;
      const choices = Array.from(cached.ids, ([id, label], index) => m(Button, {
        icon: 'fas fa-paperclip', onclick: () => window.extOperations.report('attachment', id, null),
      }, '举报' + label + (cached.ids.size > 1 ? ' ' + (index + 1) : '')));
      if (styleId) choices.push(m(Button, {
        icon: 'fas fa-palette', onclick: () => window.extOperations.report('style', styleId, null),
      }, '举报帖子样式'));
      return m(Dropdown, { buttonClassName: 'Button Button--link Button--icon ExtPosts-actionIcon',
        menuClassName: 'Dropdown-menu--right', icon: 'far fa-flag', caretIcon: '', accessibleToggleLabel: '举报附件或样式' }, choices);
    }

    class ActivityModal extends Modal {
      oninit(vnode) {
        super.oninit(vnode);
        this.post = this.attrs.post;
        this.mode = this.attrs.mode;
        this.path = '/posts/' + this.post.id();
        this.viewedHash = this.post.attribute('extPostActivity')?.contentHash;
        this.tipKey = app.session.user?.id() + ':' + this.post.id();
        this.items = [];
        this.amount = '';
        this.tipReason = '';
        this.load();
        if (this.mode === 'tip' && app.session.user) this.loadWallet();
      }

      className() { return 'ExtPosts-activityModal'; }
      title() { return this.mode === 'rating' ? '帖子评分' : '帖子打赏'; }

      applySummary(summary) {
        this.summary = summary;
        this.post.pushData({ attributes: { extPostActivity: {
          postRating: summary.postRating, average: summary.average, count: summary.count, tipCount: summary.tipCount,
          canTip: summary.canTip, contentHash: this.viewedHash,
        } } });
      }

      async load(cursor = null) {
        if (this.loading) return;
        this.loading = true;
        this.listError = '';
        try {
          const page = cursor ? '?limit=20&cursor=' + encodeURIComponent(cursor) : '';
          const { data, meta } = await api(this.path + '/activity' + page);
          if (!this.summary) {
            this.score = data.summary.myScore ?? '';
            this.reason = data.summary.myReason;
          }
          this.applySummary(data.summary);
          const visible = new Map((cursor ? this.items : []).map(item => [item.kind + ':' + item.id, item]));
          for (const item of data.items) visible.set(item.kind + ':' + item.id, item);
          this.items = [...visible.values()];
          this.cursor = meta.nextCursor;
        } catch (error) {
          this.listError = errorMessage(error);
        } finally {
          this.loading = false;
          m.redraw();
        }
      }

      async loadWallet() {
        this.walletLoading = true;
        this.walletError = '';
        try {
          this.balances = (await api('/wallet/balances')).data.filter(row => row.currency.enabled);
          if (!this.balances.some(row => row.currency.id === this.currency)) {
            this.currency = this.balances[0]?.currency.id ?? '';
          }
        } catch (error) {
          this.walletError = errorMessage(error);
        } finally {
          this.walletLoading = false;
          m.redraw();
        }
      }

      async readNewContent() {
        if (this.ratingBusy) return;
        this.ratingBusy = true;
        try {
          await app.store.find('posts', this.post.id(), {}, { background: true });
          this.hide();
        } catch (error) {
          this.ratingError = errorMessage(error);
        } finally {
          this.ratingBusy = false;
          m.redraw();
        }
      }

      async saveRating(score) {
        if (this.ratingBusy) return;
        this.ratingBusy = true;
        this.ratingError = '';
        try {
          const body = score === null ? { score } : { score, reason: this.reason, contentHash: this.viewedHash };
          const { data } = await api(this.path + '/rating', 'PUT', body);
          this.applySummary(data);
          this.score = data.myScore ?? '';
          this.reason = data.myReason;
          await this.load();
        } catch (error) {
          this.ratingError = errorMessage(error);
          if (errorCode(error) === 'content_changed') this.stale = true;
        } finally {
          this.ratingBusy = false;
          m.redraw();
        }
      }

      rating() {
        const rating = this.summary;
        const { overview, form } = window.ExtRating;
        const stale = this.stale || this.viewedHash !== rating.contentHash;
        const valid = /^(?:0|[1-9]\d?|100)(?:\.\d{1,2})?$/.test(this.score) && Number(this.score) <= 100;
        const changed = rating.myScore === null || Number(this.score) !== Number(rating.myScore)
          || this.reason.trim() !== rating.myReason || rating.needsReview;
        let status = rating.myScore === null ? '' : '已评 ' + rating.myScore + ' 分';
        if (rating.needsReview) status = '正文已修改，请复核原评分。';

        return [
          overview(rating, 100, 2),
          rating.canRate && stale ? button('查看最新正文', () => this.readNewContent(), this.ratingBusy) : null,
          rating.canRate || rating.myScore !== null ? form({
            legend: '我的帖子评分', busy: this.ratingBusy, status, error: this.ratingError,
            canSave: rating.canRate && !stale && valid && changed, canWithdraw: rating.myScore !== null,
            save: () => this.saveRating(this.score), withdraw: () => this.saveRating(null),
            fields: rating.canRate ? m('.ExtPosts-ratingFields', [
              field('分数（0–100）', this.score, value => { this.score = value; }, { type: 'number', step: '0.01', min: 0, max: 100 }),
              field('理由（可选，对能看帖的人公开）', this.reason, value => { this.reason = value; }, { maxlength: 1000 }),
            ]) : null,
          }) : null,
        ];
      }

      async sendTip(currency, units) {
        if (this.tipBusy || (!units && !pendingTips.has(this.tipKey))) return;
        const payload = pendingTips.get(this.tipKey) ?? {
          requestId: crypto.randomUUID(), currencyId: currency.id, amount: units, reason: this.tipReason,
        };
        pendingTips.set(this.tipKey, payload);
        this.tipBusy = true;
        this.tipError = '';
        this.tipNotice = '';
        try {
          await api(this.path + '/tips', 'POST', payload);
          pendingTips.delete(this.tipKey);
          this.amount = '';
          this.tipReason = '';
          this.tipNotice = '打赏成功，流水已入账。';
          await Promise.all([this.load(), this.loadWallet()]);
        } catch (error) {
          if (error.status >= 400 && error.status < 500) pendingTips.delete(this.tipKey);
          this.tipError = errorMessage(error);
        } finally {
          this.tipBusy = false;
          m.redraw();
        }
      }

      tip() {
        if (pendingTips.has(this.tipKey)) {
          return button('重试同一笔打赏', () => this.sendTip(null, null), this.tipBusy, true);
        }
        if (!this.summary.canTip) return null;
        if (this.walletLoading && !this.balances) return m('p[role=status]', '正在读取钱包…');
        if (this.walletError) return button('重新读取钱包', () => this.loadWallet(), this.walletLoading);
        if (!this.balances?.length) return m('p', '当前没有可用于打赏的币种。');
        const current = this.balances.find(row => row.currency.id === this.currency);
        if (!current) return null;
        const { currency, amount } = current;
        const units = minorAmount(this.amount, currency.scale);
        const affordable = units !== null && BigInt(amount) >= BigInt(units);
        const recipient = this.post.user()?.displayName();

        return m('form.ExtPosts-tipForm', { onsubmit: event => {
          event.preventDefault();
          if (affordable) this.sendTip(currency, units);
        } }, m('fieldset', { disabled: this.tipBusy }, [
          recipient ? m('p', '打赏给 ' + recipient) : null,
          select('币种', currency.id, this.balances.map(row => [row.currency.id, row.currency.name]), value => {
            this.currency = value;
            this.amount = '';
          }),
          m('p', '可用余额 ' + formatAmount(amount, currency.scale) + ' ' + currency.name),
          field('金额', this.amount, value => { this.amount = value; }, { inputmode: 'decimal', maxlength: 28 }),
          field('留言（可选，对能看帖的人公开）', this.tipReason, value => { this.tipReason = value; }, { maxlength: 1000 }),
          m('button.Button.Button--primary[type=submit]', { disabled: !affordable }, '确认打赏'),
        ]));
      }

      content() {
        return m('.Modal-body', [
          this.summary && this.mode === 'rating' ? this.rating() : null,
          this.summary && this.mode === 'tip' ? [
            this.tip(),
            this.tipError ? m('p[role=alert]', this.tipError) : null,
            this.tipNotice ? m('p[role=status]', this.tipNotice) : null,
          ] : null,
          this.summary ? m('h3', ['最近活动', this.summary.tipCount ? m('small', ' · 打赏 ' + this.summary.tipCount + ' 次') : null]) : null,
          this.items.length ? m('ol.ExtPosts-activityList', this.items.map(item => m('li', { key: item.kind + ':' + item.id }, [
            m('strong', item.author ?? '论坛用户'), ' · ',
            item.kind === 'rating' ? item.score + ' 分' : '打赏 ' + formatAmount(item.amount, item.currency.scale) + ' ' + item.currency.name,
            m('time', { datetime: item.occurredAt }, new Date(item.occurredAt).toLocaleString()),
            item.reason ? m('p', [item.reason, app.session.user && window.extOperations && m('button.Button.Button--link[type=button]', {
              title: '举报留言', 'aria-label': '举报留言', onclick: () => window.extOperations.report(item.kind,
                item.kind === 'rating' ? this.post.id() + ':' + item.id : item.id, item.reasonVersion),
            }, m('i.icon.far.fa-flag', { 'aria-hidden': 'true' }))]) : null,
          ]))) : this.summary && !this.loading ? m('p', '暂无评分或打赏。') : null,
          this.loading ? m('p[role=status]', '正在读取…') : null,
          this.listError ? m('p[role=alert]', this.listError) : null,
          this.cursor || this.listError ? button(this.listError ? '重试' : '更多活动', () => this.load(this.cursor), this.loading) : null,
        ]);
      }
    }

    reg.onLoad('core', 'forum/components/CommentPost', module => {
      extend((module.default ?? module).prototype, 'actionItems', function (items) {
        const post = this.attrs.post;
        if (post.isHidden()) return;
        if (items.has('like')) {
          const like = items.get('like');
          const liked = Boolean(app.session.user && post.likes()?.includes(app.session.user));
          items.setContent('like', m(like.tag, {
            ...like.attrs,
            className: 'Button Button--icon ExtPosts-actionIcon',
            icon: liked ? 'fas fa-thumbs-up' : 'far fa-thumbs-up',
            title: extractText(like.children),
            'aria-label': extractText(app.translator.trans('flarum-likes.forum.post.like_link')),
            'aria-pressed': String(liked),
          }));
        }
        const reports = reportOptions(post);
        if (reports) items.add('ext-file-reports', reports, -14);
        const activity = post.attribute('extPostActivity');
        if (!activity) return;
        const open = mode => event => {
          event.currentTarget.focus({ preventScroll: true });
          app.modal.show(ActivityModal, { post, mode });
        };
        if (activity.postRating) {
          const label = activity.count ? '评分 ' + activity.average.toFixed(2) + '（' + activity.count + '）' : '评分';
          items.add('ext-post-rating', m(Button, {
            className: 'Button Button--icon ExtPosts-actionIcon',
            icon: 'fas fa-star',
            title: label,
            'aria-label': label,
            onclick: open('rating'),
          }), -12);
        }
        if (activity.canTip || activity.tipCount || pendingTips.has(app.session.user?.id() + ':' + post.id())) {
          const label = activity.tipCount ? '打赏（' + activity.tipCount + '）' : '打赏';
          items.add('ext-post-tip', m(Button, {
            className: 'Button Button--icon ExtPosts-actionIcon ExtPosts-tipButton',
            icon: 'fas fa-coins',
            title: label,
            'aria-label': label,
            onclick: open('tip'),
          }), -13);
        }
      });
    });
  }, -10);
})();

module.exports = {};
