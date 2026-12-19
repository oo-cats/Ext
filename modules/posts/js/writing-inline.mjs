import { Decoration, ViewPlugin, WidgetType } from '@codemirror/view';

const references = /!?\[((?:\\.|[^\]\\\n]){0,255})\]\(attachment:([a-f0-9]{32})\)|\[\[([^\[\]\n]{1,300})\]\]/gu;

class Reference extends WidgetType {
  constructor(raw, label, icon, image) {
    super();
    Object.assign(this, { raw, label, icon, image });
  }
  eq(other) { return other.raw === this.raw; }
  toDOM() {
    const span = document.createElement('span');
    span.className = 'ExtWriting-reference';
    span.title = this.raw;
    span.setAttribute('aria-label', this.raw);
    if (this.image) {
      const img = document.createElement('img');
      img.loading = 'lazy';
      img.alt = '';
      img.addEventListener('error', () => span.textContent = this.raw, { once: true });
      img.src = app.forum.attribute('apiUrl') + '/ext/attachments/images/' + this.image;
      span.append(img);
    } else {
      const icon = document.createElement('i');
      icon.className = 'fas fa-' + this.icon;
      icon.setAttribute('aria-hidden', 'true');
      span.append(icon);
    }
    span.append(document.createTextNode(this.label));
    return span;
  }
  ignoreEvent() { return false; }
}

function visible(view, parser) {
  const { doc, selection } = view.state;
  const decorations = [];
  const first = parser.bodyStart;
  for (const { from, to } of view.visibleRanges) {
    for (const hit of doc.sliceString(from, to).matchAll(references)) {
      const start = from + hit.index, end = start + hit[0].length;
      if (start < first || selection.ranges.some(r => r.from <= end && r.to >= start)) continue;
      if (!parser.canStartReference(start)) continue;
      const ref = hit[3];
      const music = ref && /^music:(?:track:[a-f0-9]{32}|playlist:[1-9]\d{0,9})\|([^|]+)$/.exec(ref);
      const cite = ref && /^cite:([^|]+)(?:\|([^|]+))?$/.exec(ref);
      const wiki = ref?.startsWith('wiki:') && window.ExtObjectProperties.wikiReference(hit[0]);
      if (ref && !music && !cite && !wiki) continue;
      if (wiki?.variant === 'card' && doc.lineAt(start).text.trim() !== hit[0]) continue;
      const image = hit[0].startsWith('!') ? hit[2] : null;
      const icon = hit[2] ? 'paperclip' : music ? 'music' : cite ? 'quote-right' : 'book';
      const text = hit[2] ? hit[1] || (image ? '图片' : '附件')
        : music?.[1] ?? cite?.[2] ?? cite?.[1] ?? (wiki.alt || 'Wiki #' + wiki.target);
      const widget = new Reference(hit[0], text, icon, image);
      decorations.push(Decoration.replace({ widget }).range(start, end));
    }
  }
  return Decoration.set(decorations);
}

export function inlineReferences(driver) {
  return ViewPlugin.fromClass(class {
    constructor(view) { this.draw(view); }
    draw(view) {
      this.decorations = visible(view, driver.parser);
    }
    update(update) {
      if (update.docChanged || update.selectionSet || update.viewportChanged || update.transactions.some(t => t.reconfigured)) this.draw(update.view);
    }
  }, {
    decorations: value => value.decorations,
    eventHandlers: {
      mousedown(event, view) {
        const span = event.target.closest?.('.ExtWriting-reference');
        if (!span) return false;
        event.preventDefault();
        driver.moveCursorTo(view.posAtDOM(span));
        return true;
      },
    },
  });
}
