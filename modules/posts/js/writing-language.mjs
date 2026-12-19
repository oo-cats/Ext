import { markdown, markdownKeymap } from '@codemirror/lang-markdown';
import { bracketMatching, syntaxHighlighting, HighlightStyle } from '@codemirror/language';
import { keymap } from '@codemirror/view';
import { tags } from '@lezer/highlight';

const highlighting = HighlightStyle.define([
  { tag: tags.heading, fontWeight: '700', color: 'var(--link-color)' },
  { tag: tags.strong, fontWeight: 'bold' },
  { tag: tags.emphasis, fontStyle: 'italic' },
  { tag: tags.link, color: 'var(--link-color)' },
  { tag: [tags.url, tags.monospace], color: 'var(--primary-color)' },
  { tag: [tags.processingInstruction, tags.meta, tags.quote], color: 'var(--muted-color)' },
]);
export const language = [
  markdown({ addKeymap: false }), bracketMatching(), syntaxHighlighting(highlighting), keymap.of(markdownKeymap),
];
