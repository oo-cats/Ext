// @ext-layout
#let rail = 26mm
#let gap = 5mm
#let credit(it) = text(font: ext-sans, size: small, fill: ink, it)
#context {
  // Measure once. Only notes that need an index entry consume a number.
  let markers = (:)
  let appendix = (:)
  for (key, note) in notes.pairs() {
    let badge = "[" + str(appendix.len() + 1) + "]"
    let name = note.name + (if note.source == "" { "" } else { " " + badge })
    let fits = note.name != "" and measure(credit(name)).width <= rail - 3mm
    if fits and note.source == "" {
      markers.insert(key, credit(name))
    } else {
      appendix.insert(key, badge)
      markers.insert(key, link(label("credit-" + key), credit(if fits { name } else { badge })))
    }
  }

  show block: it => {
    let key = if it.has("label") { str(it.label) } else { "" }
    if key.starts-with("signed-") {
      block(width: 100% - rail - gap, it)
    } else if key in markers {
      block(breakable: true, {
        place(left, dx: 100% + gap, dy: 1pt, block(
          width: rail, inset: (left: 2mm), stroke: (left: .5pt + ink), markers.at(key),
        ))
        it
      })
    } else { it }
  }
  include "body.typ"
  if appendix.len() > 0 {
    heading(level: 1, numbering: none)[署名与来源]
    for (key, badge) in appendix.pairs() {
      let note = notes.at(key)
      let row = grid(columns: (12mm, 1fr),
        link(label(key), credit(badge)), attribution(note.name, note.source),
      )
      [#block(above: .85em, row)#label("credit-" + key)]
    }
  }
}
#verify-notes()
