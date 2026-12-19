(() => {
  'use strict';

  app.initializers.add('local-ext-music-playback-completion', () => {
    const { registerOptions } = window.ExtEditorCompletion;
    const playback = {
      className: 'ExtMusic-suggestions',
      label: '音频播放控制',
      choices: [
        ['queue', 'tail', '加入队尾'],
        ['queue', 'head', '加入队首'],
        ['queue', 'next', '插到当前曲目后'],
        ['play', 'manual', '仅加入队列'],
        ['play', 'now', '点击后立即播放'],
      ],
    };
    registerOptions('reference', {
      ...playback,
      available: (composer, mark, parser) => !window.ExtMusicTracklist?.isTrackRow(mark, composer, parser),
    });
    registerOptions('tracklist', {
      ...playback,
      available: composer => Boolean(window.ExtDocumentTypes?.forComposer(composer)?.markers?.includes('music.tracklist')),
    });
  });
})();

module.exports = {};
