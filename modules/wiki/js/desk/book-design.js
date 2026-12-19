const api = path => app.forum.attribute('apiUrl') + '/ext/wiki' + path;
const request = (...args) => window.ExtWikiEditions.request(...args);
const alert = (type, message) => app.alerts.show({ type }, message);
const failure = e => ({
  cover_unavailable: '封面已经失效，请重新选图或改用文字封面。',
  cover_board_forbidden: '请先由画板管理员授权这份刊物使用画板。',
  cover_preview_busy: '封面正在试排，请稍后再试。',
  cover_preview_limit: '临时选图已到上限，请稍后再试。',
  export_render_failed: '封面排版失败，请检查图片或换图重试。',
  renderer_pending: '画板正在生成，请稍后刷新。',
  visible_version_changed: '画板已更新，请刷新后重新选择。',
  board_revision_unavailable: '画板已更新，请刷新后重新选择。',
})[e?.response?.errors?.[0]?.code] || window.ExtWikiEditions.failure(e);
const action = (caption, onclick, disabled = false, style = '') =>
  m('button.Button[type=button]', { onclick, disabled, className: style }, caption);
const select = (title, value, items, update) => m('label', [title, m('select.FormControl', {
  value, onchange: e => update(e.target.value),
}, items.map(([id, label, disabled]) => m('option', { value: id, disabled: !!disabled }, label)))]);
const issueLabel = period => period && /^\d{4}-\d\d$/.test(period)
  ? period.slice(0, 4) + ' 年 ' + Number(period.slice(-2)) + ' 月号' : '';
const colors = { titleColor: '#184750', paper: '#faf4e8', accent: '#145e5b' };
const previewDefaults = { ...colors, titleSize: 40, focusX: .5, focusY: .5, zoom: 1, shade: 0, align: 'left' };
const captions = { none: '书名和目录同页', plain: '文字封面', banner: '完整横幅',
  bleed: '铺满裁切', contain: '整图留白', image: '整页原图，无文字' };

function thumbnail({ label, title, period, cover, style, src, number, onload }) {
  const s = { ...previewDefaults, ...style };
  const layout = cover?.layout || 'none';
  const crop = layout === 'bleed';
  const focus = (s.focusX * 100) + '% ' + (s.focusY * 100) + '%';
  const length = Array.from(title || '').length;
  const titleSize = Math.min(s.titleSize, length <= 12 ? 72 : length <= 28 ? 35 : length <= 54 ? 23 : length <= 100 ? 16 : 11);
  return m('.ExtPrint-preview', m('.ExtPrint-sheet', {
    'data-layout': layout,
    style: { background: s.paper, color: s.titleColor, textAlign: s.align },
  }, [
    src && layout !== 'plain' && layout !== 'none' && m('.ExtPrint-art', m('img', {
      loading: 'lazy', src, alt: s.alt || '', onload,
      style: { filter: 'brightness(' + (100 - s.shade) + '%)',
        objectPosition: crop ? focus : 'center', transformOrigin: focus, transform: crop ? 'scale(' + s.zoom + ')' : '' },
    })),
    layout !== 'image' && [
      m('.ExtPrint-issue', [label ?? issueLabel(period), number && '第 ' + number + ' 版'].filter(Boolean).join(' · ')),
      m('.ExtPrint-title', { style: { fontSize: (titleSize / 5.95) + 'cqw' } }, title || '未命名文档'),
      layout === 'none' ? m('.ExtPrint-subject', '目录') : [
        m('.ExtPrint-subject', { style: { fontSize: (s.subtitle?.length >= 48 ? '2.35cqw' : '3.7cqw') } }, s.subtitle),
        m('.ExtPrint-credit', s.credit),
      ],
    ],
  ]));
}

class Design {
  oninit({ attrs }) {
    this.open = !!attrs.open;
    this.attrs = attrs;
    this.history = [];
    if (this.open) this.load();
  }
  onremove() { this.closed = true; }
  get catalogueId() {
    const id = this.attrs.catalogueId;
    return id && id !== 'new' ? String(id) : undefined;
  }
  get period() { return this.attrs.period || undefined; }
  get cover() { return this.attrs.value.cover || { source: 'text', layout: 'none' }; }
  get style() { return { ...this.schema?.defaults, ...this.attrs.value.style }; }
  get context() { return [this.catalogueId, this.period, this.cover.assetId].join('/'); }
  async load() {
    if (this.loading) return;
    this.error = null;
    this.loading = true;
    const editor = this.attrs.editor || this;
    try {
      editor.pdfSchemaRequest ??= request('/pdf-templates').catch(error => {
        editor.pdfSchemaRequest = null;
        throw error;
      });
      this.schema = editor.pdfSchema = await editor.pdfSchemaRequest;
    }
    catch { this.error = '无法加载排版模板。'; }
    finally { this.loading = false; if (!this.closed) m.redraw(); }
    if (!this.closed && this.schema) this.loadSources();
  }
  async loadSources(more = false) {
    const context = this.context;
    const key = this.sourceToken = {};
    this.sourceError = false;
    this.sourcesLoading = true;
    const query = new URLSearchParams();
    if (this.catalogueId) query.set('catalogueId', this.catalogueId);
    if (this.cover.assetId) query.set('assetId', this.cover.assetId);
    if (more) query.set('cursor', this.sources.nextCursor);
    try {
      const result = await request('/cover-sources?' + query);
      if (this.closed || this.sourceToken !== key || this.context !== context) return;
      this.sources = result;
      this.history = [...(more ? this.history : []), ...result.periods.filter(item => item.closedAt)];
    } catch { if (this.sourceToken === key) this.sourceError = true; }
    finally {
      if (!this.closed && this.sourceToken === key) {
        this.sourcesLoading = false;
        m.redraw();
      }
    }
  }
  update(patch) {
    if (!this.closed && !this.attrs.disabled) this.attrs.onchange(patch);
  }
  setStyle(values) { this.update({ style: { ...this.style, ...values } }); }
  async perform(task) {
    if (this.busy || this.closed) return;
    this.busy = true;
    const context = this.context;
    try {
      const apply = await task();
      if (!this.closed && this.context === context) apply?.();
    } catch (error) { if (!this.closed) alert('error', failure(error)); }
    finally { this.busy = false; if (!this.closed) m.redraw(); }
  }
  chooseImage() {
    const context = this.context;
    window.ExtAttachmentEditor.pick({ kind: 'image', onpick: file => {
      if (this.closed || this.context !== context) return;
      if (!window.confirm('确认授权这张图片用于当前刊物？发行后，读者可在网页和 PDF 中查看。')) return;
      this.pin({ attachmentId: file.id, consent: true });
    } });
  }
  pin(values) {
    this.perform(async () => {
      const result = await request('/covers', { ...values, catalogueId: this.catalogueId });
      return () => {
        const layout = result.width / result.height >= 2 ? 'banner' : 'contain';
        this.update({ cover: { source: 'asset', layout, assetId: result.assetId } });
      };
    });
  }
  useBoard(board) {
    this.pin({ boardId: board.boardId, periodId: board.periodId, revision: board.revision });
  }
  revoke() {
    if (!window.confirm('撤回后，所有使用这张封面授权的已发行版本、校样和文件都无法再访问。仅需替换封面时请直接选新图。确认撤回？')) return;
    this.perform(async () => {
      await request('/covers/' + this.cover.assetId, undefined, 'DELETE');
      return () => {
        this.update({ cover: { source: 'text', layout: 'plain' } });
        alert('success', '这张封面的授权已撤回，当前已换成文字封面。');
      };
    });
  }
  grant() {
    const allow = !this.sources.granted;
    if (!allow && !window.confirm('停止向这份刊物授权后，受托编者无法再从画板取图。已发行版本保留原图。')) return;
    this.perform(async () => {
      await request('/cover-sources/' + this.catalogueId, { allow }, 'PUT');
      return () => { this.loadSources(); alert('success', allow ? '已允许本刊使用画板。' : '已停止后续授权。'); };
    });
  }
  get proofData() {
    const { value, number } = this.attrs;
    return { title: value.title?.trim(), template: value.template, label: this.attrs.label, period: this.period, number, catalogueId: this.catalogueId,
      cover: this.cover, style: this.style };
  }
  preview() {
    const requestData = this.proofData;
    this.perform(async () => {
      const result = await request('/cover-previews', requestData);
      return () => {
        this.proof = { ...result, signature: JSON.stringify(requestData) };
      };
    });
  }
  templateOptions() {
    const { value } = this.attrs;
    const { templates } = this.schema;
    const current = templates.find(template => template.key === value.template);
    const fields = current?.fields || [];
    return [
      m('.ExtPrint-pair', [
        select('正文模板', value.template, templates.map(t=>[t.key, t.label]), template => this.update({ template })),
        this.color('accent','主色'),
      ]),
      m('small', current?.description || (current ? '使用站点注册的排版模板。' : '当前模板不可用，请重新选择。')),
      fields.length > 0 && m('details', [
        m('summary', '正文、目录与页码'),
        m('.ExtPrint-pair', fields.map(field => {
          const s = this.style;
          if (field === 'font') return select('字体', s.font, [['serif','思源宋体'],['sans','思源黑体']], font => this.setStyle({ font }));
          if (field === 'pages' || field === 'header') return m('label.ExtPrint-check', [
            m('input[type=checkbox]', { checked: s[field], onchange: e=>this.setStyle({ [field]:e.target.checked }) }),
            field === 'pages' ? '显示页码' : '显示页眉',
          ]);
          const [label,min,max,step] = ({ size:['正文字号 (pt)',8,18,.5], heading:['主标题字号 (pt)',12,42,1],
            margin:['页边距 (mm)',12,33,1], depth:['目录深度',1,6,1], leading:['行间距 (em)',.2,2,.05] })[field];
          return this.slider(field, label, min, max, step);
        })),
      ]),
    ];
  }
  color(field, label) {
    return m('label', [label, m('input.FormControl[type=color]', {
      value: this.style[field], onchange:e => this.setStyle({ [field]:e.target.value }),
    })]);
  }
  text(field, label, maxlength) {
    return m('label', [label,m('input.FormControl', { value: this.style[field], maxlength,
      oninput:e=>this.setStyle({[field]:e.target.value}) })]);
  }
  slider(field,label,min,max,step) {
    const percent = field === 'focusX' || field === 'focusY';
    const current = this.style[field];
    return m('label', [label+' · '+(percent ? Math.round(current*100)+'%' : current),
      m('input[type=range]', { min, max, step, value:current, oninput:e=>this.setStyle({[field]:+e.target.value}) }),
    ]);
  }
  sourceOptions() {
    const { current, granted, canManage, canUse, monthly, timezone, nextCursor, canRevoke } = this.sources || {};
    const c = this.cover;
    const dynamic = c.source === 'current' || c.source === 'monthly';
    const sources = [['none','书名和目录同页'], ['plain','文字封面'], ['pick','从我的附件选择…']];
    if (c.assetId) sources.push(['asset','已固定的封面图片']);
    if (current && canUse) sources.push(['fixed','使用当前画板 · 第 '+current.number+' 版 r'+current.revision]);
    if (this.catalogueId) {
      sources.push(['current','定稿时的公开画板',!canUse], ['monthly','每期取月末画板',!canUse]);
    }
    const pick = source => {
      if (source==='pick') return this.chooseImage();
      if (source==='fixed') return this.useBoard(current);
      if (source==='asset') return;
      this.update({ cover: source==='none'||source==='plain' ? { source:'text',layout:source }
        : { source, boardId:current?.boardId || '1', layout:'banner', fallback:c.fallback || 'wait' } });
    };
    return [
      select('封面来源', c.source==='text' ? c.layout : c.source, sources, pick),
      this.sourcesLoading && m('small[role=status]','正在读取画板…'),
      this.sourceError && m('.ExtPrint-buttons', ['无法读取画板。',action('重试',()=>this.loadSources())]),
      this.sources && !canUse && m('small', '本刊使用画板前需要画板管理员授权。'),
      dynamic && m('small', c.source==='monthly'
        ? monthly ? '按画板的 '+timezone+' 月末归档取图，请确认与刊物时区一致。' : '画板尚未开启按月换版，缺图时会按下方策略处理。'
        : '保存稿件时使用届时公开的画板。月初换版后可能是新画面。'),
      dynamic && select('缺图时', c.fallback || 'wait', [['wait','等待主编处理'], ['text','使用文字封面']],
        fallback=>this.update({ cover:{...c, fallback} })),
      c.source!=='text' && select('图片布局', c.layout, ['banner','bleed','contain','image'].map(id=>[id,captions[id]]),
        layout=>this.update({cover:{...c,layout}})),
      canManage && m('details', [
        m('summary', '画板归档与授权'),
        this.history.length > 0 ? select('使用指定归档', '', [['','选择已归档的画板'], ...this.history.map(board=>[
          board.periodId, '第 '+board.number+' 版 · '+board.closedAt.slice(0,10)+(board.revision?'':' · 等待生成'), !board.revision,
        ])], value=>{ if(value) this.useBoard(this.history.find(item=>item.periodId===value)); }) : m('small','暂无可选的归档。'),
        m('.ExtPrint-buttons', [
          nextCursor && action('更多归档',()=>this.loadSources(true),this.sourcesLoading),
          action('刷新画板',()=>this.loadSources(),this.sourcesLoading,'Button--link'),
          this.catalogueId && action(granted?'停止授权本刊取图':'授权本刊取图',()=>this.grant()),
        ]),
      ]),
      canRevoke && c.assetId && m('details', [m('summary', '封面授权'),
        action('撤回这张封面的授权',()=>this.revoke(),false,'Button--danger')]),
    ];
  }
  coverOptions() {
    const c=this.cover;
    const s=this.style;
    return [
      c.layout!=='image' && m('.ExtPrint-pair', [
        this.text('subtitle','专题或副标题',100), this.text('credit','封面署名',120),
      ]),
      m('details', [
        m('summary', '颜色、标题与图片'),
        m('.ExtPrint-pair', [
          this.color('paper','纸色'),
          c.layout!=='image' && this.color('titleColor','文字颜色'),
          c.layout!=='image' && select('标题位置',s.align,[['left','左'],['center','中'],['right','右']], align=>this.setStyle({align})),
          c.layout!=='image' && this.slider('titleSize','封面字号 (pt)',16,72,1),
          c.source!=='text' && this.text('alt','图片替代文字',200),
          c.source!=='text' && this.slider('shade','黑色遮罩 (%)',0,100,1),
        ]),
      ]),
      c.layout==='bleed' && [
        m('.ExtPrint-pair', [this.slider('focusX','水平焦点',0,1,.01), this.slider('focusY','垂直焦点',0,1,.01),
          this.slider('zoom','放大倍数',1,4,.05), action('重置裁切',()=>this.setStyle({focusX:.5,focusY:.5,zoom:1}))]),
        m('small','铺满会裁切原图，横幅插画可切换「完整横幅」。'),
      ],
    ];
  }
  previewPanel() {
    const c=this.cover, attrs=this.attrs;
    const source=this.sources?.current;
    const src=c.assetId ? api('/covers/'+c.assetId+'?thumb=1'+(this.catalogueId?'&catalogueId='+this.catalogueId:''))
      : source?.preview ? app.forum.attribute('apiUrl')+'/'+source.preview.replace(/^\/+/,'') : null;
    const proof=this.proof?.signature===JSON.stringify(this.proofData) ? this.proof : null;
    return m('.ExtPrint-view', [
      proof ? m('button.ExtPrint-enlarge[type=button]', {
        'aria-label':'放大查看封面', onclick:e=>e.currentTarget.nextElementSibling.showModal(),
      }, m('img.ExtPrint-proof',{src:'data:image/png;base64,'+proof.png,alt:'Typst 封面试排'}))
        : thumbnail({title:attrs.value.title,label:attrs.label,period:this.period,number:attrs.number,style:this.style,cover:c,src}),
      proof && m('dialog.ExtPrint-full', {
        'aria-label':'封面试排大图', onclick:e=>{ if (e.target===e.currentTarget) e.currentTarget.close(); },
      }, [
        m('img',{src:'data:image/png;base64,'+proof.png,alt:'Typst 封面试排大图'}),
        m('button.Button[type=button]', {onclick:e=>e.currentTarget.closest('dialog').close()}, '关闭'),
      ]),
      (c.source==='current'||c.source==='monthly') && m('small', '示意使用当前画板，出刊时重新取图。'),
      c.layout!=='none' && action(proof?'返回即时预览':this.busy?'处理中…':'看实际排版',
        ()=>{ if (proof) this.proof=null; else this.preview(); },this.busy || !attrs.value.title?.trim()),
      m('small', proof?'Typst 单页试排，点击放大':'布局示意，长标题会自动缩小'),
    ]);
  }
  view({attrs}) {
    this.attrs=attrs;
    if (this.lastContext!==this.context) {
      this.sources=null;
      this.history=[];
      if (this.lastContext!==undefined && this.open && this.schema) this.loadSources();
      this.lastContext=this.context;
    }
    const key=attrs.value.template;
    const label=this.schema?.templates.find(t=>t.key===key)?.label;
    return m('details.ExtBook-layout.ExtPrint', {open:this.open, ontoggle:e=>{
      this.open=e.target.open;
      if(this.open && !this.schema && !this.loading) this.load();
    }}, [
      m('summary', '封面与排版'+(label?' · '+label:'')+' · '+captions[this.cover.layout]),
      this.open && (this.error ? m('.ExtPrint-buttons',[this.error,action('重试',()=>this.load())])
        : !this.schema ? m('p[role=status]', '正在读取排版模板…')
        : m('fieldset.ExtPrint-body', {disabled:this.busy || attrs.disabled}, [
          m('.ExtPrint-stack', [
            ...this.templateOptions(),
            ...this.sourceOptions(),
            this.cover.layout!=='none' && this.coverOptions(),
            action('恢复默认配色与排版',()=>this.setStyle({...this.schema.defaults,subtitle:this.style.subtitle,credit:this.style.credit,alt:this.style.alt}),
              false,'Button--link'),
          ]),
          this.previewPanel(),
        ])),
    ]);
  }
}
export default Object.assign(attrs=>m(Design,attrs), { thumbnail });
