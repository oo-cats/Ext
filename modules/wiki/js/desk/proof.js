const button = (caption, onclick, disabled = false, style = '') =>
  m('button.Button[type=button]', { onclick, disabled, className: style }, caption);
const note = (type, description) => app.alerts.show({ type }, description);
const request = (...args) => window.ExtWikiEditions.request(...args);
const failure = e => window.ExtEditorial.failure(e);
const intro = text => text && m('section.ExtRead-intro', [m('h2', '编者按'), m('p', text)]);
const reviewMessages = {
  audience: '这份校样含受限稿件，请核对读者范围后签发。',
  articles: '原帖内容与计划核准时不同，请核对后签发。',
  replies: '精选回复的顺序或内容与计划核准时不同，请核对后签发。',
  unconfirmed: '本次内容尚未核准，请核对后签发。',
};

function difference(changes, inspect, busy) {
  if (!changes?.added) return null;
  return [
    m('p', '较当前版新增 ' + changes.added.length + ' 篇，撤下 ' + changes.removed + ' 篇，更新 '
      + changes.changed.length + ' 篇' + (changes.reordered ? '，篇序有调整' : '') + '。'),
    changes.changed.length > 0 && m('small', changes.changed.join(' · ')),
    changes.introduction && m('p', '编者按已修改'),
    changes.replies.map(change => {
      const detail = [change.added && '新增 ' + change.added, change.removed && '移除 ' + change.removed,
        change.changed && '更新 ' + change.changed, change.reordered && '换序'].filter(Boolean).join('、');
      return m('.ExtBook-actions', { key: change.id }, [
        button(change.title, () => inspect(change.id), busy, 'Button--link'),
        m('small', '精选回复 · ' + detail),
      ]);
    }),
  ];
}

const local = value => {
  const date = new Date(value);
  return new Date(date.getTime() - date.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
};
const date = value => new Date(value).toLocaleString('zh-CN', { dateStyle: 'medium', timeStyle: 'short' });
async function work(editor, action, details = {}) {
  if (editor.busy || editor.dirty) return;
  editor.busy = true;
  clearTimeout(editor.timer);
  const { data, path } = editor;
  const body = { version: data.version, ...details };
  const print = action === 'proofs';
  const endpoint = print || !data.proofId ? path : path + '/proofs/' + data.proofId;
  if (print) body.requestId = window.ExtEditorial.retryKey(editor, ['proof', body]);
  try {
    const result = await request(endpoint + '/' + action, body);
    if (editor.gone) return;
    editor.accept(result);
    note('success', print ? '正在制作校样，离开页面不会中断排版。'
      : action === 'cancel' ? '已取消，本册改由发布者签发。'
      : result.state === 'published' ? '已发行。' : '已签发，将按计划公开。');
  } catch (e) {
    if (editor.gone) return;
    editor.conflict = Number(e.status) === 409;
    note('error', failure(e));
  } finally { editor.busy = false; if (!editor.gone) m.redraw(); }
}
class Approval {
  oninit({ attrs }) {
    this.editor = attrs.editor;
    this.path = this.editor.path + '/proofs/' + this.editor.data.proofId;
    this.later = Date.parse(this.editor.data.releaseAt) > Date.now();
    this.time = this.later ? local(this.editor.data.releaseAt) : '';
  }
  onremove() { this.closed = true; }
  async inspect(entry) {
    if (this.reading) return;
    this.reading = true;
    try {
      const result = await request(this.path + (entry ? '?entry=' + entry : ''));
      this.sample = entry ? { ...this.sample, page: result.page } : result;
    } catch (err) { if (!this.closed) note('error', failure(err)); }
    finally { this.reading = false; if (!this.closed) m.redraw(); }
  }
  view() {
    const { data, busy } = this.editor;
    const ready = data.state === 'ready';
    const valid = !this.later || Date.parse(this.time) > Date.now();
    return m('section.ExtProof.ExtDesk-stack', [
      m('.ExtBook-actions', [
        m('h2', ready ? '校样已就绪' : '已签发 · ' + date(data.releaseAt) + ' 公开'),
        button(this.sample ? '收起网页样张' : '网页样张', () => this.sample ? this.sample = null : this.inspect(), this.reading || busy),
        m('a.Button', { target: '_blank', rel: 'noopener', href: app.forum.attribute('apiUrl') + '/ext/wiki' + this.path + '/pdf?inline=1' }, '校样 PDF'),
      ]),
      reviewMessages[data.reviewReason] && m('p.ExtBook-warning', reviewMessages[data.reviewReason]),
      data.warnings?.length > 0 && m('small', '请核对未定位的引用。' + data.warnings.join('、')),
      this.sample && m('section.ExtBook-sample', [
        m('small', this.sample.items.length + ' 篇 · ' + (this.sample.replyCount || 0) + ' 条精选回复'),
        difference(this.sample.changes, id => this.inspect(id), this.reading),
        this.sample.page.id === this.sample.items[0].id && intro(this.sample.introduction),
        m('select.FormControl[aria-label=样张篇目]', { value: String(this.sample.page.id), disabled: this.reading,
          onchange: e => this.inspect(e.target.value) }, this.sample.items.map(({ id, title }) => m('option', { value: id }, title))),
        m('.Post-body', { inert: true }, m.trust(this.sample.page.html)),
      ]),
      m('.ExtBook-actions', [
        m('small', data.guest == null ? '阅读权限待核对' : data.guest ? '访客可读' : '含受限内容'),
        ready && data.access.publish && [
          m('label.ExtBook-check', [m('input[type=checkbox]', { checked: this.later, disabled: busy, onchange: e => this.later = e.target.checked }), '定时发行']),
          this.later && m('label', ['本地时间', m('input.FormControl[type=datetime-local]', {
            value: this.time, min: local(Date.now()), disabled: busy, oninput: e => this.time = e.target.value,
          })]),
          !valid && m('small', '请指定一个未来时间。'),
          button(this.later ? '签发并排期' : '签发并立即公开', () => work(this.editor, 'approve', this.later
            ? { now: false, releaseAt: new Date(this.time).toISOString().replace('.000Z', 'Z') } : { now: true }), busy || !valid, 'Button--primary'),
        ],
        !data.access.publish && ready && m('small', '等待发布者签发。'),
      ]),
    ]);
  }
}

function panel(editor) {
  const { data, access, busy, dirty } = editor;
  const canCancel = access.publish && !dirty && (data.auto || ['rendering','scheduled'].includes(data.state)) && data.state !== 'published';
  const signing = ['ready','scheduled'].includes(data.state) && data.proofId && !dirty;
  return [
    data.error && m('p.ExtBook-warning[role=alert]', failure({ response: { errors: [{ code: data.error }] } })),
    data.state === 'ready' && dirty && m('p.ExtBook-warning', '保存这些修改后需要重新制作校样。'),
    data.auto && data.state !== 'published' && m('p.ExtBook-warning', '本册已安排自动签发。调整已核准的内容前请发布者改为手动。'),
    data.state === 'rendering' && m('p[role=status]', [editor.polling ? '正在制作网页和 PDF…' : '仍在排版，可稍后回来查看。',
      button('刷新', () => editor.reload(), busy, 'Button--link')]),
    canCancel && button(data.state === 'scheduled' ? '取消排期' : data.state === 'rendering' ? '停止制作' : '改为手动签发',
      () => work(editor, 'cancel'), busy, 'Button--link'),
    signing && m(Approval, { editor }),
  ];
}
export default { panel, intro, difference, create: editor => work(editor, 'proofs') };
