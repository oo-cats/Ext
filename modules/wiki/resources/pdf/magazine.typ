// @ext-layout
// Keep figures, tables and body at full width. Each chapter has its own opening.
#let people = if "authors" in meta and meta.authors.len() > 0 { meta.authors } else { (:) }
#show heading: it => {
  let key = if it.has("label") { str(it.label) } else { "" }
  if it.level == 1 and not key.starts-with("doc-") {
    pagebreak(weak: true)
    block(sticky: true, width: 100%, stroke: (top: 1.5pt + ink), inset: (top: 4mm), text(fill: ink, it))
  } else { it }
  if key in people {
    block(sticky: true, above: .65em, below: 1.3em,
      text(font: ext-sans, size: small + .75pt, fill: ink, people.at(key)))
  }
}
#show block: it => annotated(it, show-name: false)
#include "body.typ"
#verify-notes()
