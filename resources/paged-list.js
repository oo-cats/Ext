(() => {
  'use strict';

  window.ExtCommunity.createPagedList = (fetchPage, isCurrent) => {
    const positions = new Map();
    let request = null;

    function merge(items, replace) {
      if (replace || list.items === null) {
        list.items = [];
        positions.clear();
      }
      for (const item of items) {
        const id = item.id;
        const position = positions.get(id) ?? list.items.length;
        positions.set(id, position);
        list.items[position] = item;
      }
    }

    const list = {
      items: null,
      nextCursor: null,
      failure: null,
      get busy() { return request !== null; },
      find(id) { return list.items?.[positions.get(id)]; },
      replace(items, nextCursor = list.nextCursor) {
        request = null;
        merge(items, true);
        list.nextCursor = nextCursor;
      },
      async load(cursor = null) {
        if (request || !isCurrent()) return;
        const active = request = {};
        const accepts = () => request === active && isCurrent();
        list.failure = null;
        try {
          const response = await fetchPage(cursor);
          if (!accepts()) return;
          merge(response.data, cursor === null);
          list.nextCursor = response.meta?.nextCursor ?? null;
          return response;
        } catch (error) {
          if (accepts()) list.failure = { cursor, error };
        } finally {
          if (request === active) request = null;
        }
      },
      retry() {
        if (list.failure) return list.load(list.failure.cursor);
      },
    };

    return list;
  };
})();
module.exports = {};
