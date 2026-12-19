(() => {
  'use strict';

  // Cursor pages can overlap when a row changes while the reader is browsing.
  function createPageRows() {
    const positions = new Map();
    return {
      items: null,
      find(id) { return this.items?.[positions.get(id)]; },
      merge(items, replace = false) {
        if (replace || this.items === null) {
          this.items = [];
          positions.clear();
        }
        for (const item of items) {
          const id = item.id;
          const position = positions.get(id) ?? this.items.length;
          positions.set(id, position);
          this.items[position] = item;
        }
      },
    };
  }

  window.ExtCommunity.createPageRows = createPageRows;
  window.ExtCommunity.createPagedList = (fetchPage, isCurrent) => {
    let request = null;
    const list = {
      ...createPageRows(),
      nextCursor: null,
      failure: null,
      get busy() { return request !== null; },
      replace(items, nextCursor = list.nextCursor) {
        request = null;
        list.merge(items, true);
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
          list.merge(response.data, cursor === null);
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
