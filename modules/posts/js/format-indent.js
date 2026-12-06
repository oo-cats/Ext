(function (tag, text) {
  for (let offset = tag.getPos() - 2; offset >= 0; offset -= 1) {
    if (text[offset] === '\n') return;
    if (text[offset] !== ' ' && text[offset] !== '\t') {
      tag.invalidate();
      return;
    }
  }
})
