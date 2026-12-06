(() => {
  'use strict';

  const valueLimit = 8 * 1024;
  const instanceLimit = 32 * 1024;
  const encoder = new TextEncoder();
  const bytes = value => encoder.encode(value).length;
  const errors = {
    showcase_storage_conflict: '另一处已经更新这张展柜。请重新读取后再保存。',
    showcase_storage_key_unavailable: '此模板未声明这个存储键。',
    showcase_storage_limit: '展柜数据超出容量。请缩小后再保存。',
    showcase_storage_unavailable: '此展柜的存储已不可用。请重新打开主页。',
    showcase_storage_unsaved: '请先保存主页草稿，再保存这张展柜的数据。',
    showcase_storage_busy: '请等待主页操作完成，再保存展柜数据。',
    showcase_storage_read_only: '此处只能读取已发布的展柜数据。',
    showcase_storage_value_invalid: '请提供有效的 JSON 值。',
  };
  const failure = (code, status, message) => Object.assign(new Error(errors[code] ?? message ?? '展柜数据请求失败。请重试。'),
    { code, status });

  function encode(value) {
    let json;
    const depths = new WeakMap();
    try {
      json = JSON.stringify(value, function (_key, item) {
        if (['undefined', 'function', 'symbol', 'bigint'].includes(typeof item)
          || (typeof item === 'number' && !Number.isFinite(item))) throw new Error('invalid JSON value');
        if (item && typeof item === 'object') {
          const depth = (depths.get(this) ?? 0) + 1;
          if (depth >= 16) throw new Error('JSON value is too deeply nested');
          depths.set(item, depth);
        }
        return item;
      });
    } catch {
      throw failure('showcase_storage_value_invalid');
    }
    if (typeof json !== 'string') throw failure('showcase_storage_value_invalid');
    if (bytes(json) > valueLimit) throw failure('showcase_storage_limit');
    return json;
  }

  function declared(keys, key) {
    if (typeof key !== 'string' || !Object.hasOwn(keys, key)) throw failure('showcase_storage_key_unavailable');
  }

  function decode(values, key) {
    return values && Object.hasOwn(values, key) ? JSON.parse(values[key]) : undefined;
  }

  function readOnly(keys, values) {
    return Object.freeze({
      mode: 'public', writable: false,
      async get(key) {
        declared(keys, key);
        return keys[key].publish ? decode(values(), key) : undefined;
      },
      async set() { throw failure('showcase_storage_read_only'); },
      async delete() { throw failure('showcase_storage_read_only'); },
    });
  }

  function sample(keys) {
    const values = Object.create(null);
    return Object.freeze({
      mode: 'preview', writable: Object.keys(keys).length > 0,
      async get(key) {
        declared(keys, key);
        return decode(values, key);
      },
      async set(key, value) {
        declared(keys, key);
        const json = encode(value);
        const next = { ...values, [key]: json };
        if (Object.values(next).reduce((size, item) => size + bytes(item), 0) > instanceLimit) {
          throw failure('showcase_storage_limit');
        }
        values[key] = json;
      },
      async delete(key) {
        declared(keys, key);
        delete values[key];
      },
    });
  }

  function owner({ cardId, ownerId, template, active, durable, onChange, published }) {
    const keys = template.storageKeys ?? {};
    const hasKeys = Object.keys(keys).length > 0;
    const identity = { templateKey: template.key, templateVersion: template.version };
    const path = '/ext/profiles/me/showcase-storage/' + encodeURIComponent(cardId);
    let current;
    let stale = false;
    let queue = Promise.resolve();
    const available = () => active() && app.session.user?.id() === ownerId;

    function serialize(operation) {
      const next = queue.then(operation);
      queue = next.catch(() => {});
      return next;
    }

    async function request(method, body) {
      if (!available()) throw failure('showcase_storage_unavailable');
      if (!durable()) throw failure('showcase_storage_unsaved');
      const url = app.forum.attribute('apiUrl').replace(/\/$/, '') + path;
      try {
        const response = await app.request({
          url: method === 'GET' ? url + '?' + new URLSearchParams(identity) : url,
          method, body, background: true, errorHandler() {},
        });
        if (!available()) throw failure('showcase_storage_unavailable');
        if (!durable()) throw failure('showcase_storage_unsaved');
        current = response.data;
      } catch (error) {
        current = undefined;
        const code = error.code ?? error.response?.errors?.[0]?.code;
        if (published && error.status === 404 && code === 'showcase_storage_unavailable') stale = true;
        throw failure(code, error.status);
      }
      if (method === 'PATCH') onChange?.(current);
      return current;
    }

    const read = () => current ?? request('GET');
    const mutate = (changes, remove) => serialize(async () => {
      if (!available() || stale) throw failure('showcase_storage_unavailable');
      if (!durable()) throw failure('showcase_storage_unsaved');
      const { revision } = await read();
      await request('PATCH', { ...identity, expectedRevision: revision, changes, remove });
    });

    return Object.freeze({
      mode: 'owner', get writable() { return hasKeys && available() && durable() && !stale; },
      async get(key) {
        declared(keys, key);
        return serialize(async () => {
          if (!available()) throw failure('showcase_storage_unavailable');
          if (!durable()) return;
          if (!stale) {
            try { return decode((await read()).values, key); }
            catch (error) { if (!stale) throw error; }
          }
          return keys[key].publish ? decode(published(), key) : undefined;
        });
      },
      async set(key, value) {
        declared(keys, key);
        return mutate({ [key]: encode(value) }, []);
      },
      async delete(key) {
        declared(keys, key);
        return mutate({}, [key]);
      },
    });
  }

  window.ExtShowcaseStorage = { owner, readOnly, sample, failure };
})();
