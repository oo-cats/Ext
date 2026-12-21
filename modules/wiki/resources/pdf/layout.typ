#let meta = ext-meta
#let opts = ext-opts
#let ink = rgb(opts.accent)
#let gutter = opts.margin * 1mm
#let muted = luma(92)
#let small = calc.clamp(opts.size * .83, 8, 11) * 1pt
#let caption(body) = text(font: ext-sans, size: small, fill: muted, body)
#let running-title = {
  let chars = meta.title.clusters()
  if chars.len() > 40 { chars.slice(0, 40).join() + "…" } else { meta.title }
}
#set page(
  paper: "a4", margin: (x: gutter, y: gutter),
  header: context {
    if opts.header and counter(page).get().first() > 1 {
      align(right, text(font: ext-sans, size: 8.5pt, fill: muted, running-title))
    }
  },
  footer: if opts.pages { align(center, text(font: ext-sans, size: 9pt, fill: muted, context counter(page).display())) },
)
#set image(width: 100%)
#set text(lang: "zh", font: if opts.font == "sans" { ext-sans } else { ext-serif }, size: opts.size * 1pt)
#set par(justify: true, leading: opts.leading * 1em, spacing: 1.1em)
#set heading(numbering: none)
#show heading: set block(above: 1.45em, below: .8em, sticky: true)
#show heading: it => {
  set text(font: ext-sans, size: calc.max(opts.size, opts.heading - (it.level - 1) * 2) * 1pt)
  it
}
#show link: set text(fill: ink)
#show quote.where(block: true): set par(spacing: .5em, justify: false)
#set table(stroke: .35pt + luma(193))
#show table: set text(font: ext-sans, size: calc.max(8, opts.size * .92) * 1pt)
// Pandoc sets the outer table's padding explicitly. Apply spacing at cell level.
#show table: set table.cell(inset: (x: .85em, y: .36em))
#if ext-cover.layout == "none" {
  align(center, {
    v(12mm)
    text(size: 23pt, weight: "bold", meta.title)
    if "number" in meta or "issue" in meta { v(3mm); text(size: 12pt, fill: ink, ext-label) }
    v(4mm)
    caption(meta.at.split(" ").first())
  })
  v(10mm)
} else {
  counter(page).update(1)
}
#if "introduction" in meta and meta.introduction != "" {
  [#block(sticky: true, below: .8em,
    text(font: ext-sans, size: opts.heading * 1pt, weight: "bold", fill: ink, "编者按"),
  ) <intro>]
  for line in meta.introduction.split("\n") {
    if line.trim() != "" { par(line.trim()) }
  }
  v(1em, weak: true)
}
#outline(title: [目录], depth: opts.depth)
#pagebreak()
#let notes = if meta.bylines.len() > 0 { meta.bylines } else { (:) }
// Keep reply credits with their first lines, outside the numbered article outline.
#show block: it => {
  let key = if it.has("label") { str(it.label) } else { "" }
  if key.ends-with("-replies") {
    block(width: 100%, above: 2em, sticky: true, inset: (top: 1em), stroke: (top: .7pt + ink), text(fill: ink, it))
  } else if key.contains(regex("^doc-[0-9]+-reply-[0-9]+$")) {
    block(above: 1.4em, below: .65em, sticky: true, caption(it))
  } else { it }
}
// Check the labels independently of the context that lays out the body.
#let verify-notes() = context {
  for key in notes.keys() {
    assert(query(label(key)).len() == 1, message: "Missing or duplicate paragraph label: " + key)
  }
}

#let attribution(name, source) = {
  set par(justify: false, leading: .5em)
  caption({
    if name != "" { text(fill: ink, weight: "medium", name) }
    if name != "" and source != "" { h(1em) }
    if source != "" { [来源　#source] }
  })
}

// The labelled paragraph can span pages. Keep its last lines with the note.
#let annotated(it, show-name: true) = {
  let note = if it.has("label") { notes.at(str(it.label), default: none) }
  let name = if show-name and note != none { note.name } else { "" }
  if note == none or (name == "" and note.source == "") { return it }
  block(sticky: true, breakable: true, below: .65em, it)
  block(above: .65em, below: 1.25em, attribution(name, note.source))
}
