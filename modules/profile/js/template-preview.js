(() => {
  'use strict';

  const assets = new Map();
  const apiRequests = new Map();
  const sampleImagePrefix = 'data:image/svg+xml,';
  const samplePosts = [
    { id: '2147483601', title: '晒一晒我的周末书架', scope: 'topics', number: 1 },
    { id: '2147483602', title: '分享一个整理 Wiki 的小技巧', scope: 'topics', number: 1 },
    { id: '2147483603', title: '晒一晒我的周末书架', scope: 'replies', number: 3 },
  ];
  const sampleCollection = [
    { id: '1', title: '午后远航', meta: '动画', image: null },
    { id: '2', title: '星河旅店', meta: '游戏', image: null },
    { id: '3', title: '穿过遥远山脉的末班列车', meta: '动画', image: null },
  ];

  function apiUrl(path, query) {
    if (typeof path !== 'string' || !path.startsWith('/') || path.length > 2048) throw new Error('请输入论坛 API 路径。');
    for (const segment of path.slice(1).split('/')) {
      const decoded = decodeURIComponent(segment);
      if (!decoded || decoded === '.' || decoded === '..' || /[\s\\/?#\u0000-\u001f\u007f]/.test(decoded)) {
        throw new Error('请输入论坛 API 路径。');
      }
    }
    if (query == null || typeof query !== 'object' || Array.isArray(query)) throw new Error('查询参数须为对象。');
    const base = new URL(app.forum.attribute('apiUrl').replace(/\/+$/, '') + '/', location.href);
    const url = new URL(path.slice(1), base);
    if (url.origin !== location.origin || !url.pathname.startsWith(base.pathname)) throw new Error('请输入论坛 API 路径。');
    url.search = m.buildQueryString(query);
    if (url.search.length > 8192) throw new Error('查询参数过长。');
    return url.href;
  }

  async function requestApi(path, query = {}, guest = false) {
    const url = apiUrl(path, query);
    const key = JSON.stringify([guest, guest ? null : app.session?.user?.id(), url]);
    if (!apiRequests.has(key)) {
      const request = fetch(url, {
        headers: { Accept: 'application/json, application/vnd.api+json' },
        credentials: guest ? 'omit' : 'same-origin', cache: guest ? 'no-store' : 'default', redirect: 'error',
        signal: AbortSignal.timeout(8000),
      }).then(response => {
        if (!response.ok) throw Object.assign(new Error('论坛 API 请求失败。'), { status: response.status });
        return response.status === 204 ? null : response.json();
      }).finally(() => apiRequests.delete(key));
      apiRequests.set(key, request);
    }
    return apiRequests.get(key);
  }

  window.ExtTemplateApi = Object.freeze({ get: (path, query) => requestApi(path, query) });

  function textAsset(url) {
    if (!assets.has(url)) {
      assets.set(url, fetch(url, { credentials: 'omit', redirect: 'error' }).then(response => {
        if (!response.ok) throw new Error('预览资源读取失败。');
        return response.text();
      }).catch(error => { assets.delete(url); throw error; }));
    }
    return assets.get(url);
  }

  function runtimeUrl() {
    const path = 'local-ext/common/mithril-preview.js';
    const manifest = JSON.parse(document.getElementById('flarum-rev-manifest')?.textContent || '{}');
    return app.forum.attribute('jsChunksBaseUrl') + '/' + path + '?v=' + (manifest['js/' + path] ?? '1');
  }

  function sampleItems(type) {
    if (type === 'anime-grid') return [{ id: '1', title: '午后远航', slot: 4 }];
    if (type === 'wiki-collection') return sampleCollection;
    if (type === 'music') return [
      { id: '1', title: '午后电台', trackCount: 8, meta: '8 首曲目' },
      { id: '2', title: '星空漫游', trackCount: 12, meta: '12 首曲目' },
    ];
    return [
      { id: '1', title: '星河旅店', meta: '游戏', description: '在星际渡口经营旅店的模拟游戏。' },
      { id: '2', title: '午后远航', meta: '动画', description: '三位朋友沿海岸完成一次短途航行。' },
    ];
  }

  function sampleContent(fields) {
    return Object.fromEntries(Object.entries(fields ?? {}).map(([key, field]) => {
      if (field.type === 'ownPosts') return [key, samplePosts.filter(post => field.scope === 'all' || post.scope === field.scope)
        .slice(0, Math.min(field.maxItems, 2)).map(post => post.id)];
      const svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 480 300"><rect width="480" height="300" fill="#ccd8eb"/>' +
        '<circle cx="356" cy="91" r="32" fill="#f5cd91"/><path d="M0 278 154 107l91 113 64-70 171 128v22H0Z" fill="#586b8d"/></svg>';
      return [key, [{ id: 'sample', url: 'data:image/svg+xml,' + encodeURIComponent(svg), caption: field.captions ? '山间来信' : '' }]];
    }));
  }

  function samplePostResponse(state, path, query) {
    const value = query?.filter?.id;
    if (!state.samplePostIds || path !== '/posts' || typeof value !== 'string') return null;
    const ids = new Set(value.split(','));
    if ([...ids].some(id => !state.samplePostIds.has(id))) return null;
    const posts = samplePosts.filter(post => ids.has(post.id));
    if (posts.length !== ids.size) return null;
    const discussion = post => ({ id: post.id, type: 'discussions' });
    return {
      data: posts.map(post => ({ id: post.id, type: 'posts', attributes: {
        number: post.number, contentHtml: '<p>这是一条用于展柜试用的样例内容。</p>',
      }, relationships: { discussion: { data: discussion(post) } } })),
      included: query.include?.split?.(',').includes('discussion') ? posts.map(post => ({
        ...discussion(post), attributes: { title: post.title, slug: post.id + '-showcase-sample' },
      })) : [],
    };
  }

  function contentImages(content, image) {
    return Object.fromEntries(Object.entries(content).map(([key, items]) => [key, items.map(item =>
      typeof item === 'string' ? item : { ...item, url: image(item.url) })]));
  }

  function themeMode(theme) {
    if (theme === 'light' || theme === 'dark') return theme;
    const current = document.documentElement.dataset.theme;
    if (current?.startsWith('dark')) return 'dark';
    if (current?.startsWith('light')) return 'light';
    return matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
  }

  function localImageUrl(source) {
    if (typeof source !== 'string' || !source || source.length > 2048) return null;
    const base = new URL(app.forum.attribute('apiUrl').replace(/\/+$/, '') + '/ext/attachments/images/', location.href);
    if (base.origin !== location.origin) return null;
    if (/^[0-9a-f]{32}$/.test(source)) return new URL(source, base).href;
    let url;
    try { url = new URL(source, location.href); }
    catch { return null; }
    if (url.origin !== location.origin || url.origin !== base.origin || !url.pathname.startsWith(base.pathname)
      || !/^[0-9a-f]{32}$/.test(url.pathname.slice(base.pathname.length))) return null;
    return new URL(url.pathname.slice(base.pathname.length), base).href;
  }

  function isSampleImage(source) {
    return typeof source === 'string' && source.startsWith(sampleImagePrefix) && source.length <= 8192;
  }

  window.ExtTemplateResources = {
    live: Object.freeze({ async image(source) { return localImageUrl(source); } }),
    readOnlyContent: Object.freeze({ writable: false, async pick() { throw new Error('请在主页编辑器中选择内容。'); } }),
  };

  async function loadImage(url, credentials = 'same-origin') {
    try {
      const response = await fetch(url, { credentials, redirect: 'error', signal: AbortSignal.timeout(2500) });
      const type = response.headers.get('content-type') ?? '';
      const limit = 8 * 1024 * 1024;
      if (!response.ok || !/^image\/(?:png|jpeg|webp|gif|avif)(?:;|$)/i.test(type)
        || Number(response.headers.get('content-length')) > limit) return null;
      const blob = await response.blob();
      if (blob.size > limit) return null;
      if (blob.size <= 512 * 1024 || typeof createImageBitmap !== 'function') return blob;
      const bitmap = await createImageBitmap(blob);
      try {
        const scale = Math.min(1, 960 / Math.max(bitmap.width, bitmap.height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(bitmap.width * scale));
        canvas.height = Math.max(1, Math.round(bitmap.height * scale));
        canvas.getContext('2d').drawImage(bitmap, 0, 0, canvas.width, canvas.height);
        return await new Promise(resolve => canvas.toBlob(result => resolve(result ?? blob), 'image/webp', 0.86));
      } finally {
        bitmap.close();
      }
    } catch { return null; }
  }

  async function frameAssets(state, frame) {
    const ids = frame.items.map(item => localImageUrl(item.image));
    const background = localImageUrl(frame.background);
    const wanted = new Set([background, ...ids].filter(Boolean));
    const content = contentImages(frame.content, source => {
      if (isSampleImage(source)) return source;
      const url = localImageUrl(source);
      if (url) wanted.add(url);
      return url;
    });
    const previous = state.images;
    const next = new Map();
    state.images = next;
    const urls = [...wanted];
    const images = [];
    let bytes = 0;
    for (let index = 0; index < urls.length && state.images === next; index += 6) {
      const batch = urls.slice(index, index + 6);
      const blobs = await Promise.all(batch.map(url => {
        const pending = previous.get(url) ?? loadImage(url);
        next.set(url, pending);
        return pending;
      }));
      for (const [offset, blob] of blobs.entries()) {
        const url = batch[offset];
        if (blob && bytes + blob.size <= 16 * 1024 * 1024) {
          bytes += blob.size;
          images.push([url, blob]);
        } else {
          next.delete(url);
        }
      }
    }
    return {
      ...frame, images, content, background, partial: images.length !== urls.length,
      items: frame.items.map((item, i) => item.image ? { ...item, image: ids[i] } : item),
    };
  }

  function frameRunner(token) {
    const root = document.querySelector('main');
    const style = document.querySelector('#preview-css');
    const status = document.querySelector('#preview-status');
    const part = name => ({ 'data-style-part': name });
    const actions = {
      openItem: (...args) => previewAction('openItem', args),
      playPlaylist: (...args) => previewAction('playPlaylist', args),
    };
    const images = new Map();
    const dynamicImages = new Map();
    const pending = new Map();
    let imageBytes = 0;
    let imageGeneration = 0;
    let nextId = 0;
    let port, frame, active, previousSource, nextSource, nextComponent, runtime, request, mounted;
    let previousStorageEpoch, nextStorageEpoch;
    function ask(kind, detail) {
      return new Promise((resolve, reject) => {
        const id = ++nextId;
        port.postMessage({ kind, id, ...detail });
        pending.set(id, { resolve, reject });
      });
    }
    const api = Object.freeze({
      get: (path, query = {}) => ask('api-get', { path, query }),
    });

    async function previewAction(operation, args) {
      const message = await ask('showcase-action', { operation, args });
      if (typeof message === 'string') status.textContent = message;
      return message;
    }

    function resetDynamicImages() {
      imageGeneration++;
      for (const image of dynamicImages.values()) URL.revokeObjectURL(image.url);
      dynamicImages.clear();
      imageBytes = 0;
    }

    async function resourceImage(source, epoch, generation) {
      if (typeof source !== 'string' || source.length > 2048 || generation !== imageGeneration) return null;
      for (const items of Object.values(frame?.content ?? {})) {
        const selected = items.find(item => item?.id === source && item.url);
        if (selected) return selected.url;
      }
      const cached = dynamicImages.get(source);
      if (cached) {
        dynamicImages.delete(source);
        dynamicImages.set(source, cached);
        return cached.url;
      }
      const blob = await ask('resource-image', { epoch, source });
      if (!blob || blob.size > 16 * 1024 * 1024 || generation !== imageGeneration) return null;
      const existing = dynamicImages.get(source);
      if (existing) return existing.url;
      while (dynamicImages.size >= 32 || imageBytes + blob.size > 16 * 1024 * 1024) {
        const [key, old] = dynamicImages.entries().next().value;
        dynamicImages.delete(key);
        URL.revokeObjectURL(old.url);
        imageBytes -= old.size;
      }
      const url = URL.createObjectURL(blob);
      dynamicImages.set(source, { url, size: blob.size });
      imageBytes += blob.size;
      return url;
    }

    function report(kind, value, diagnostic) {
      port?.postMessage({ kind, value, diagnostic, request });
    }

    function describeError(error, phase, url, event) {
      const diagnostic = { phase };
      if (url) {
        let line;
        let column;
        if (event?.filename === url) {
          line = event.lineno;
          column = event.colno;
        } else if (error?.fileName === url) {
          line = error.lineNumber;
          column = error.columnNumber;
        } else if (typeof error?.stack === 'string') {
          const start = error.stack.indexOf(url + ':');
          const match = start < 0 ? null : /^:(\d+)(?::(\d+))?/.exec(error.stack.slice(start + url.length));
          if (match) {
            line = Number(match[1]);
            column = Number(match[2]);
          }
        }
        if (Number.isSafeInteger(line) && line > 0) diagnostic.line = line;
        if (diagnostic.line && Number.isSafeInteger(column) && column > 0) diagnostic.column = column;
      }
      return { message: String(error?.message || error || '预览运行失败。').slice(0, 360), diagnostic };
    }

    function failInstance(instance, error, phase, event) {
      if (instance !== active || instance.error) return;
      instance.error = describeError(error, phase, instance.url, event);
      report('error', instance.error.message, instance.error.diagnostic);
    }

    function loadRuntime(code) {
      return new Promise((resolve, reject) => {
        const url = URL.createObjectURL(new Blob([code], { type: 'text/javascript' }));
        const script = document.createElement('script');
        script.src = url;
        script.onload = () => {
          URL.revokeObjectURL(url);
          if (typeof window.m !== 'function') reject(new Error('预览运行时未就绪。'));
          else resolve(window.m);
        };
        script.onerror = () => { URL.revokeObjectURL(url); reject(new Error('预览运行时加载失败。')); };
        document.head.append(script);
      });
    }

    async function loadComponent(code, m, descriptor, generation) {
      const url = URL.createObjectURL(new Blob([code], { type: 'text/javascript' }));
      let phase = 'module';
      try {
        const { default: create } = await import(url);
        phase = 'setup';
        if (typeof create !== 'function') throw new Error('请使用 export default 导出展柜函数。');
        const { epoch, mode } = descriptor.storage;
        const storage = Object.freeze({
          mode,
          get writable() { return frame?.storage.epoch === epoch ? frame.storage.writable : descriptor.storage.writable; },
          get: key => ask('storage', { epoch, operation: 'get', key }),
          set: (key, value) => ask('storage', { epoch, operation: 'set', key, value }),
          delete: key => ask('storage', { epoch, operation: 'delete', key }),
        });
        const content = Object.freeze({
          get writable() { return frame?.storage.epoch === epoch ? frame.contentWritable : descriptor.contentWritable; },
          async pick(key) {
            if (!content.writable || !navigator.userActivation?.isActive || generation !== imageGeneration) {
              throw new Error('请在可编辑的展柜中点按按钮选择内容。');
            }
            return ask('content-pick', { epoch, key });
          },
        });
        const resources = Object.freeze({ image: source => resourceImage(source, epoch, generation) });
        const component = create({ m, part, api, storage, content, resources });
        if (typeof component?.view !== 'function') throw new Error('展柜函数须返回包含 view 的组件。');
        const instance = { url, component: Object.create(component), initialization: [] };
        for (const name of ['oninit', 'oncreate', 'onbeforeupdate', 'onupdate', 'onbeforeremove', 'onremove', 'view']) {
          const hook = component[name];
          if (typeof hook !== 'function') continue;
          Object.defineProperty(instance.component, name, { value(...args) {
            try {
              const result = hook.apply(this, args);
              if (name === 'view' || typeof result?.then !== 'function') return result;
              const completion = Promise.resolve(result).catch(error => failInstance(instance, error, name));
              if (name === 'oninit' || name === 'oncreate') instance.initialization.push(completion);
              return name === 'onbeforeremove' ? completion : result;
            } catch (error) {
              failInstance(instance, error, name);
              return undefined;
            }
          } });
        }
        return instance;
      } catch (error) {
        throw describeError(error, phase, url);
      } finally { URL.revokeObjectURL(url); }
    }

    const draw = m => {
      const { title, items, content, options, ownerId, styleId, appearance, customHeader, slotLabels } = frame;
      const bySlot = slotLabels ? new Map(items.map(item => [item.slot, item])) : null;
      const slots = slotLabels?.map((label, index) => ({ label, item: bySlot.get(index) ?? null }));
      return m('article.ExtProfile-card', { ...part('frame'), 'data-style-version': styleId, style: appearance }, [
        m('header.ExtProfile-cardHeader', { ...part('header'), hidden: customHeader },
          m('h2', part('title'), title)),
        m('.ExtProfile-cardBody', part('body'), m(active.component, {
          title, items, content, options, ownerId, actions, mode: 'preview', ...(slots ? { slots } : {}),
        })),
      ]);
    };

    window.addEventListener('error', event => {
      if (active) failInstance(active, event.error ?? event.message, 'runtime', event);
    });
    window.addEventListener('unhandledrejection', event => {
      if (active) failInstance(active, event.reason, 'async');
    });
    window.addEventListener('pagehide', event => {
      if (event.persisted) return;
      resetDynamicImages();
      for (const url of images.values()) URL.revokeObjectURL(url);
    });
    new ResizeObserver(() => report('height', Math.ceil(document.body.getBoundingClientRect().height))).observe(document.body);

    function connect(event) {
      if (event.source !== parent || !event.ports[0]) return;
      window.removeEventListener('message', connect);
      port = event.ports[0];
      port.onmessage = async ({ data }) => {
        if (data.kind === 'api-result') {
          const callbacks = pending.get(data.id);
          if (!callbacks) return;
          pending.delete(data.id);
          if (data.error) callbacks.reject(Object.assign(new Error(data.error), { status: data.status, code: data.code }));
          else callbacks.resolve(data.result);
          return;
        }
        request = data.request;
        try {
          runtime ??= loadRuntime(data.runtime);
          const m = await runtime;
          const epoch = data.frame.storage.epoch;
          if (data.reload || data.source !== previousSource || epoch !== previousStorageEpoch) {
            if (data.reload || data.source !== nextSource || epoch !== nextStorageEpoch) {
              nextSource = data.source;
              nextStorageEpoch = epoch;
              resetDynamicImages();
              nextComponent = loadComponent(data.source, m, data.frame, imageGeneration);
            }
            const component = await nextComponent;
            if (request !== data.request) return;
            active = component;
            previousSource = data.source;
            previousStorageEpoch = epoch;
            status.textContent = '';
          }
          if (request !== data.request) return;
          const wanted = new Set(data.frame.images.map(([url]) => url));
          for (const [url, object] of images) {
            if (wanted.has(url)) continue;
            URL.revokeObjectURL(object);
            images.delete(url);
          }
          for (const [url, blob] of data.frame.images) {
            if (!images.has(url)) images.set(url, URL.createObjectURL(blob));
          }
          const cover = images.get(data.frame.background);
          const content = Object.fromEntries(Object.entries(data.frame.content).map(([key, items]) => [key, items.map(item =>
            typeof item === 'string' ? item : { ...item, url: item.url?.startsWith('data:') ? item.url : images.get(item.url) })]));
          frame = { ...data.frame, content, items: data.frame.items.map(item => item.image ? { ...item, image: images.get(item.image) } : item),
            appearance: cover ? { ...data.frame.appearance, '--ext-showcase-image': 'url("' + cover + '")' } : data.frame.appearance };
          document.documentElement.dataset.theme = frame.theme;
          document.documentElement.toggleAttribute('data-embedded', frame.embedded);
          style.textContent = frame.css;
          if (!mounted) {
            m.mount(root, { view: () => draw(m) });
            mounted = true;
          } else m.redraw.sync();
          if (active.initialization.length && !active.error) {
            await Promise.all(active.initialization);
            if (request !== data.request) return;
            active.initialization.length = 0;
            m.redraw.sync();
          }
          if (active.error) report('error', active.error.message, active.error.diagnostic);
          else {
            report('height', Math.ceil(document.body.getBoundingClientRect().height));
            report('ready');
          }
        } catch (error) {
          if (request !== data.request) return;
          const details = error?.diagnostic ? error : describeError(error, 'runtime', active?.url);
          report('error', details.message, details.diagnostic);
        }
      };
    }
    window.addEventListener('message', connect);
    parent.postMessage({ showcasePreviewReady: token }, '*');
  }

  function previewDocument(nonce) {
    const policy = "default-src 'none'; script-src 'nonce-" + nonce + "' blob:; style-src 'unsafe-inline'; img-src data: blob:; " +
      "connect-src 'none'; form-action 'none'; base-uri 'none'";
    return '<!doctype html><html lang="zh-CN"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">' +
      '<meta http-equiv="Content-Security-Policy" content="' + policy + '">' +
      '<style>html{color-scheme:light dark}html[data-theme=dark]{color-scheme:dark}html[data-theme=light]{color-scheme:light}' +
      '*,*::before,*::after{box-sizing:border-box}body{margin:0;font:14px/1.5 system-ui,sans-serif;display:flow-root;color:CanvasText;overflow-wrap:anywhere}' +
      'button,input,select{font:inherit}button,summary{cursor:pointer}img{max-width:100%;height:auto}[hidden]{display:none!important}' +
      '.Button,.FormControl{max-width:100%;padding:.3rem .65rem;min-height:34px;border-radius:7px;border:1px solid ' +
      'light-dark(#dbe1e9,#424854);background:light-dark(#f3f5f8,#292e38);color:CanvasText}.Button:disabled{opacity:.55;cursor:default}' +
      '@media(pointer:coarse){.Button,.FormControl{min-height:40px}}' +
      '.ExtProfile-card{background:var(--ext-palette-surface,Canvas);color:var(--ext-palette-text,CanvasText);' +
      'border:1px solid var(--ext-palette-border,light-dark(#dbe1e9,#424854));border-radius:10px;overflow:hidden}' +
      '.ExtProfile-cardHeader,.ExtProfile-cardBody{padding:12px}.ExtProfile-cardHeader{background:var(--ext-palette-header,transparent)}' +
      '.ExtProfile-cardHeader h2{margin:0;font-size:16px;color:var(--ext-palette-heading,inherit)}' +
      'html[data-embedded] .ExtProfile-card{border:0;border-radius:0;background:transparent}' +
      '#preview-status:not(:empty){padding:6px;font-size:12px}</style><style id="preview-css"></style>' +
      '<div class="ExtProfile"><main class="ExtProfile-board"></main></div><div id="preview-status" role="status"></div><script nonce="' + nonce + '">(' +
      frameRunner.toString() + ')(' + JSON.stringify(nonce) + ');</script>';
  }

  function prepare(state) {
    clearTimeout(state.timer);
    state.token = [...crypto.getRandomValues(new Uint8Array(16))].map(n => n.toString(16).padStart(2, '0')).join('');
    state.html = previewDocument(state.token);
    state.error = '';
    state.loading = true;
    state.timer = setTimeout(() => {
      if (state.port) return;
      state.error = '预览画布加载超时。';
      state.loading = false;
      state.attrs.onerror?.(state.error, { phase: 'timeout' });
      m.redraw();
    }, 8000);
  }

  function previewStorage(state, attrs) {
    const context = attrs.storageContext;
    const mode = context?.mode ?? 'preview';
    const template = attrs.template ?? {};
    const keys = template.storageKeys ?? {};
    const identity = JSON.stringify([mode, context?.ownerId, context?.cardId, template.key, template.version, keys]);
    if (state.storage?.identity !== identity) {
      const entry = { identity, epoch: (state.storage?.epoch ?? 0) + 1, pickedImages: new Map() };
      const { owner, readOnly, sample } = window.ExtShowcaseStorage;
      if (mode === 'owner') {
        entry.adapter = owner({ cardId: context.cardId, ownerId: context.ownerId, template,
          active: () => Boolean(state.port) && state.storage === entry,
          durable: () => Boolean(state.attrs.storageContext?.durable?.()),
          onChange: value => state.attrs.storageContext?.onChange?.(value),
        });
      } else if (mode === 'public') {
        entry.adapter = readOnly(keys, () => state.attrs.storageContext?.values);
      } else {
        entry.adapter = sample(keys);
      }
      state.storage = entry;
    }
    return { mode, writable: state.storage.adapter.writable, epoch: state.storage.epoch };
  }

  function sync(state, attrs, reload = false) {
    if (!state.port || (attrs.source == null && !attrs.url)) return;
    const frame = {
      title: attrs.title ?? attrs.template?.name ?? '展柜预览',
      items: attrs.items ?? (attrs.template?.type === 'custom' ? [] : sampleItems(attrs.template?.type)),
      content: attrs.content ?? (attrs.embedded ? {} : sampleContent(attrs.template?.contentFields)),
      options: attrs.options ?? {}, ownerId: attrs.ownerId ?? null, appearance: attrs.appearance ?? {}, css: attrs.css ?? '',
      styleId: attrs.styleId, theme: themeMode(attrs.theme), customHeader: attrs.template?.customHeader === true,
      background: attrs.background, embedded: attrs.embedded === true,
      storage: previewStorage(state, attrs),
      contentWritable: Boolean(attrs.contentContext?.pick) && Object.keys(attrs.template?.contentFields ?? {}).length > 0,
    };
    if (attrs.template?.type === 'anime-grid') {
      frame.slotLabels = attrs.slotLabels ?? app.forum.attribute('extShowcaseTemplates')?.['anime-grid']?.labels ?? [];
    }
    const frameKey = JSON.stringify(frame);
    const identity = attrs.source ?? attrs.url;
    if (!reload && state.identity === identity && state.frameKey === frameKey) return;
    state.identity = identity;
    state.frameKey = frameKey;
    state.samplePostIds = attrs.samplePosts || (!attrs.embedded && attrs.content === undefined)
      ? new Set(Object.values(frame.content).flat().filter(item => typeof item === 'string')) : null;
    const request = ++state.request;
    state.error = '';
    state.loading = true;
    clearTimeout(state.timer);
    const fail = (message, diagnostic) => {
      if (state.request !== request || !state.port || state.error) return;
      state.error = message;
      state.loading = false;
      attrs.onerror?.(message, diagnostic);
      m.redraw();
    };
    state.fail = fail;
    state.onready = attrs.onready;
    state.timer = setTimeout(() => fail('预览响应超时。', { phase: 'timeout' }), 8000);
    Promise.all([textAsset(runtimeUrl()), attrs.source ?? textAsset(attrs.url), frameAssets(state, frame)]).then(([runtime, source, safeFrame]) => {
      if (state.request !== request || !state.port) return;
      state.partial = safeFrame.partial;
      state.port.postMessage({
        request, frame: safeFrame, source, runtime: state.runtimeSent ? undefined : runtime, reload,
      });
      state.runtimeSent = true;
    }).catch(error => {
      clearTimeout(state.request === request ? state.timer : undefined);
      fail(error.message, { phase: 'load' });
    });
  }

  function replyToPreviewRequest(state, port, id, action) {
    if (!Number.isSafeInteger(id)) return;
    const reply = data => {
      if (state.port === port) port.postMessage({ kind: 'api-result', id, ...data });
    };
    const run = async () => {
      if (state.port !== port) return;
      state.apiCount++;
      try {
        reply({ result: await action() });
      } catch (error) {
        reply({ error: error.message || '论坛 API 请求失败。', status: error.status, code: error.code });
      } finally {
        state.apiCount--;
        state.apiQueue.shift()?.();
      }
    };
    if (state.apiCount >= 8) {
      if (state.apiQueue.length < 32) state.apiQueue.push(run);
      else reply({ error: '等待中的请求已满，请稍后再试。' });
      return;
    }
    run();
  }

  function storageRequest(state, { epoch, operation, key, value }) {
    const storage = state.storage;
    if (!storage || storage.epoch !== epoch || !['get', 'set', 'delete'].includes(operation)) {
      throw window.ExtShowcaseStorage.failure('showcase_storage_unavailable');
    }
    const action = () => storage.adapter[operation](key, value);
    const context = state.attrs.storageContext;
    return storage.adapter.mode === 'owner' && operation !== 'get' && context?.write ? context.write(action) : action();
  }

  async function pickContent(state, { epoch, key }) {
    const scope = state.storage;
    const context = state.attrs.contentContext;
    const fields = state.attrs.template?.contentFields ?? {};
    if (scope?.epoch !== epoch || !context?.pick || typeof key !== 'string' || !Object.hasOwn(fields, key)) {
      throw new Error('此展柜的内容选择不可用。');
    }
    if (state.picking) return;
    state.picking = true;
    try {
      const ids = await context.pick(key);
      if (state.storage !== scope || !state.port) return;
      if (ids && fields[key].type === 'images') {
        scope.pickedImages.set(key, new Set(ids));
      }
      return ids;
    } finally {
      state.picking = false;
    }
  }

  async function previewImage(state, { epoch, source }) {
    const scope = state.storage;
    const url = localImageUrl(source);
    if (!url || scope?.epoch !== epoch) return null;
    const id = url.slice(-32);
    const wasPicked = [...scope.pickedImages.values()].some(ids => ids.has(id));
    if (wasPicked && scope.adapter.mode === 'preview') {
      const sample = state.attrs.contentContext?.sampleImage?.(id);
      if (isSampleImage(sample)) return new Blob([decodeURIComponent(sample.slice(sampleImagePrefix.length))], { type: 'image/svg+xml' });
    }
    const owner = () => scope.adapter.mode === 'owner' && app.session.user?.id() === state.attrs.storageContext?.ownerId;
    const selected = owner() && wasPicked;
    const key = (selected ? 'owner ' : 'guest ') + url;
    if (!state.resourceRequests.has(key)) {
      const request = loadImage(url, selected ? 'same-origin' : 'omit').finally(() => state.resourceRequests.delete(key));
      state.resourceRequests.set(key, request);
    }
    const blob = await state.resourceRequests.get(key);
    return state.storage === scope && (!selected || owner()) ? blob : null;
  }

  window.ExtTemplatePreview = {
    samplePosts, sampleCollection,
    oninit({ state, attrs }) {
      Object.assign(state, { height: 120, request: 0, apiCount: 0, apiQueue: [], attrs, images: new Map(), resourceRequests: new Map() });
      prepare(state);
    },
    onupdate({ state, attrs }) {
      state.attrs = attrs;
      sync(state, attrs);
    },
    onremove({ state }) {
      state.port?.close();
      state.port = null;
      state.apiQueue.length = 0;
      state.images.clear();
      window.removeEventListener('message', state.connect);
      clearTimeout(state.timer);
    },
    view({ state, attrs }) {
      return m('.ExtTemplatePreview', [
        state.error ? m('p.ExtTemplatePreview-status[role=alert]', [
          state.error, state.ready ? ' 当前保留上次可用预览。' : '',
          m('button.Button.Button--link', { type: 'button', onclick: () => {
            if (state.port) sync(state, attrs, true);
            else prepare(state);
          } }, '重试'),
        ]) : state.loading && !state.ready ? m('p.ExtTemplatePreview-status[role=status]', '正在准备预览…')
          : state.partial ? m('p.ExtTemplatePreview-status[role=status]', '部分图片未能载入预览。') : null,
        m('iframe.ExtTemplatePreview-frame', {
          title: attrs.title ?? '展柜试用',
          loading: attrs.embedded ? 'lazy' : undefined,
          sandbox: 'allow-scripts',
          referrerpolicy: 'no-referrer',
          srcdoc: state.html,
          style: {
            display: 'block', width: '100%', border: '0',
            maxWidth: attrs.width === 'narrow' ? '330px' : typeof attrs.width === 'number' ? attrs.width + 'px' : undefined,
            height: state.height + 'px', margin: '0 auto',
          },
          oncreate: ({ dom }) => {
            state.connect = event => {
              if (event.source !== dom.contentWindow || event.data?.showcasePreviewReady !== state.token || state.port) return;
              const { port1, port2 } = new MessageChannel();
              state.port = port1;
              port1.onmessage = ({ data }) => {
                if (data?.kind === 'api-get') {
                  replyToPreviewRequest(state, port1, data.id,
                    () => samplePostResponse(state, data.path, data.query) ?? requestApi(data.path, data.query, true));
                  return;
                }
                if (data?.kind === 'storage') {
                  replyToPreviewRequest(state, port1, data.id, () => storageRequest(state, data));
                  return;
                }
                if (data?.kind === 'content-pick') {
                  replyToPreviewRequest(state, port1, data.id, () => pickContent(state, data));
                  return;
                }
                if (data?.kind === 'resource-image') {
                  replyToPreviewRequest(state, port1, data.id, () => previewImage(state, data));
                  return;
                }
                if (data?.kind === 'showcase-action') {
                  replyToPreviewRequest(state, port1, data.id, () => window.ExtShowcaseActions.preview(data.operation, data.args,
                    path => requestApi(path, {}, true), state.attrs.items));
                  return;
                }
                if (data?.request !== state.request) return;
                if (data.kind === 'height' && Number.isFinite(data.value)) {
                  const height = Math.max(72, Math.min(1200, data.value + 1));
                  if (height === state.height) return;
                  state.height = height;
                } else if (data.kind === 'ready') {
                  if (state.error) return;
                  clearTimeout(state.timer);
                  state.ready = true;
                  state.loading = false;
                  state.error = '';
                  state.onready?.();
                } else if (data.kind === 'error') {
                  clearTimeout(state.timer);
                  const { line, column, phase } = data.diagnostic ?? {};
                  state.fail(String(data.value).slice(0, 360), {
                    line: Number.isSafeInteger(line) && line > 0 ? line : undefined,
                    column: Number.isSafeInteger(column) && column > 0 ? column : undefined,
                    phase: typeof phase === 'string' ? phase.slice(0, 24) : undefined,
                  });
                }
                m.redraw();
              };
              dom.contentWindow.postMessage(null, '*', [port2]);
              sync(state, state.attrs);
            };
            window.addEventListener('message', state.connect);
          },
        }),
      ]);
    },
  };
})();
