(() => {
  'use strict';

  const fragmentPrefix = '#invite=';
  // A 16-byte base64url value has 22 characters and four possible final characters.
  const codePattern = /^iv1_[A-Za-z0-9_-]{21}[AQgw]$/;
  const messages = {
    invitation_invalid: '邀请码不可用，请检查后重试。',
    invitation_required: '请输入邀请码。',
  };
  const errorId = 'ExtSignUp-invitationError';

  function prefill(modal, code) {
    modal.extInvitationCode = code;
    modal.extInvitationError = code ? '' : messages.invitation_invalid;
  }

  app.initializers.add('local-ext-invitation-signup', () => {
    const registry = flarum.reg;
    const { extend, override } = registry.get('core', 'common/extend');
    const modalPath = 'forum/components/SignUpModal';
    let signup;
    let opening = false;

    async function openInvitation(code) {
      if (app.session.user) {
        app.alerts.show({ type: 'info' }, '邀请码用于注册新账号。');
        return;
      }
      if (!app.forum.attribute('allowSignUp')) {
        app.alerts.show({ type: 'warning' }, '论坛目前关闭注册。');
        return;
      }
      if (signup) {
        if (!signup.loading && !signup.extInvitationCode?.trim()) {
          prefill(signup, code);
          m.redraw();
        }
        return;
      }
      if (opening) return;

      opening = true;
      try {
        await app.modal.show(() => registry.asyncModuleImport(`flarum/${modalPath}`), { extInvitationCode: code }, true);
      } catch {
        app.alerts.show({ type: 'error' }, '无法打开注册窗口，请重试。');
      } finally {
        opening = false;
      }
    }

    function consumeFragment() {
      const { hash, pathname, search } = window.location;
      if (!hash.startsWith(fragmentPrefix)) return;
      const value = hash.slice(fragmentPrefix.length);
      window.history.replaceState(window.history.state, '', pathname + search);
      const code = codePattern.test(value) ? value : '';
      // Flarum populates the session before this hook and mounts the dialogs synchronously afterwards.
      queueMicrotask(() => openInvitation(code));
    }

    app.beforeMount(() => {
      consumeFragment();
      window.addEventListener('hashchange', consumeFragment);
    });

    registry.onLoad('core', modalPath, module => {
      const prototype = (module.default ?? module).prototype;
      extend(prototype, 'oninit', function () {
        signup = this;
        if (this.attrs.extInvitationCode !== undefined) prefill(this, this.attrs.extInvitationCode);
      });
      extend(prototype, 'onremove', function () {
        if (signup === this) signup = undefined;
      });
      extend(prototype, 'fields', function (items) {
        const required = app.forum.attribute('extInvitationSignupMode') === 'required';
        const label = required ? '邀请码（必填）' : '邀请码（可选）';
        const message = this.extInvitationError;
        const input = m('input.FormControl', {
          name: 'extInvitationCode', type: 'text', value: this.extInvitationCode ?? '', required,
          maxlength: 64, autocomplete: 'off', autocapitalize: 'off', spellcheck: false, disabled: this.loading,
          'aria-label': label, placeholder: label,
          'aria-invalid': message ? 'true' : undefined,
          'aria-describedby': message ? errorId : undefined,
          oninput: event => {
            this.extInvitationCode = event.target.value;
            this.extInvitationError = '';
          },
          onupdate: ({ dom }) => {
            if (!this.loading && this.extInvitationFocus) {
              this.extInvitationFocus = false;
              dom.focus();
            }
          },
        });
        const error = message ? m('p.helpText', { id: errorId, role: 'alert' }, message) : null;
        items.add('extInvitationCode', m('.Form-group', [input, error]), 0);
      });
      extend(prototype, 'submitData', function (body) {
        const code = this.extInvitationCode?.trim();
        if (code) body.extInvitationCode = code;
      });
      override(prototype, 'onerror', function (original, error) {
        const errors = error?.response?.errors ?? [];
        const fieldErrors = errors.filter(item => Object.hasOwn(messages, item.code));
        if (error.status !== 422 || !fieldErrors.length) return original(error);

        this.extInvitationError = messages[fieldErrors[0].code];
        this.extInvitationFocus = true;
        if (fieldErrors.length !== errors.length) return original(error);
        this.alert = null;
      });
    });
  });
})();
module.exports = {};
