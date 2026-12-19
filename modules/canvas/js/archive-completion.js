(() => {
  'use strict';

  const { register, request } = window.ExtEditorCompletion;
  const canvas = () => app.forum.attribute('extCanvas');

  register('canvas:archive:', {
    className: 'ExtCanvas-archiveSuggestions',
    available: () => canvas()?.canEmbedArchives === true,
    label: '选择画板归档',
    menu: { label: '画板归档', icon: 'fas fa-palette', order: 5 },
    empty: '没有匹配的已归档版本',
    query: value => {
      const text = value.trim();
      if (!text) return 'recent';
      return text.match(/^(?:第\s*)?([1-9][0-9]{0,18})(?:\s*版)?$/)?.[1] ?? null;
    },
    async search(query, signal) {
      const board = canvas();
      if (!board?.canEmbedArchives) return [];
      const params = new URLSearchParams(query === 'recent' ? { limit: 30 } : { number: query, limit: 1 });
      const { data } = await request('/admin/canvas/boards/' + board.id + '/periods?' + params, { signal });
      return data.map(period => ({
        key: period.periodId,
        label: period.title + ' · 第 ' + period.number + ' 版',
        detail: new Date(period.closedAt).toLocaleDateString() + ' 归档',
        text: '\n\n[[canvas:archive:' + board.id + ':' + period.periodId + ']]\n\n',
      }));
    },
  });
})();

module.exports = {};
