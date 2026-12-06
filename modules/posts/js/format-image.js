// Embedded as a TextFormatter tag filter. Parser functions are in its generated scope.
(function (tag, text, suffix, rules) {
  const end = tag.getEndTag();
  if (!end || text.slice(tag.getPos(), tag.getPos() + 2) !== '![') return;

  const offset = end.getPos() + end.getLen();
  const match = suffix.exec(text.slice(offset, offset + 160));
  if (!match) return;

  const options = match[1].trim().split(/[ \t]+/).filter(Boolean);
  const layout = Object.create(null);
  for (const option of options) {
    const separator = option.indexOf('=');
    if (separator < 0) return;
    const name = option.slice(0, separator);
    let value = option.slice(separator + 1);
    if ((name === 'width' || name === 'height') && /^[0-9]+$/.test(value)) value += 'px';
    if (!Object.hasOwn(rules, name) || Object.hasOwn(layout, name) || !rules[name].test(value)) return;
    layout[name] = value;
  }
  if (!options.length) return;

  for (const [name, value] of Object.entries(layout)) tag.setAttribute('ext' + name, value);
  tag.cascadeInvalidationTo(addIgnoreTag(offset, match[0].length));
})
