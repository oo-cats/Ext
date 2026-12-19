// User-entered text and filenames always come from JSON, never generated Typst markup.
#let ext-meta = json("export.json")
#set document(title: ext-meta.title)
#let ext-serif = ("Noto Serif CJK SC", "Source Han Serif SC", "Libertinus Serif", "DejaVu Sans")
#let ext-sans = ("Noto Sans CJK SC", "Source Han Sans SC", "DejaVu Sans")
#let ext-label = if "issue" in ext-meta { ext-meta.issue.label } else if "number" in ext-meta { [第 #ext-meta.number 版] } else { [] }
#let ext-cover = if "cover" in ext-meta { ext-meta.cover } else { (layout: "none") }
#let ext-opts = if "style" in ext-meta { ext-meta.style } else { (font: "serif", size: 10.5, heading: 20, leading: 0.7, margin: 21, depth: 6, header: true, pages: true, accent: "#145e5b") }
#let ext-front(c, s) = {
  let w = 210mm
  let h = 297mm
  let full = c.layout == "bleed"
  let image-only = c.layout == "image"
  let ink = rgb(s.titleColor)
  let shade = rgb(0%, 0%, 0%, s.shade * 1%)
  let side = if s.align == "right" { right } else if s.align == "center" { center } else { left }
  let art(y, ht, crop: false) = {
    let r = c.width / c.height
    let scale = if crop { s.zoom } else { 1 }
    let bw = if crop { calc.max(w, ht * r) * scale } else { calc.min(w, ht * r) }
    let bh = bw / r
    let x = (w - bw) * (if crop { s.focusX } else { 0.5 })
    let dy = (ht - bh) * (if crop { s.focusY } else { 0.5 })
    place(top + left, dy: y, block(width: w, height: ht, clip: true, {
      place(top + left, dx: x, dy: dy, image(c.path, width: bw, height: bh, alt: s.alt))
      if s.shade > 0 { place(top + left, dx: x, dy: dy, rect(width: bw, height: bh, fill: shade, stroke: none)) }
    }))
  }
  page(width: w, height: h, margin: 0pt, fill: rgb(s.paper), header: none, footer: none, numbering: none, {
    set text(font: ext-serif, lang: "zh", fill: ink)
    set par(leading: 0.55em)
    if full { art(0pt, h, crop: true) }
    if image-only { art(0pt, h) }
    if c.layout == "banner" { art(106mm, 58mm) }
    if c.layout == "contain" { art(83mm, 121mm) }
    if not image-only {
      let title-y = if c.layout == "plain" { 76mm } else { 39mm }
      let subject-y = if c.layout == "contain" { 211mm } else { 185mm }
      let row(y, body) = place(top + left, dx: 17mm, dy: y, block(width: 176mm, align(side, body)))
      let adjusted-size = calc.min(s.titleSize, if ext-meta.title.len() <= 12 { 72 } else if ext-meta.title.len() <= 28 { 35 } else if ext-meta.title.len() <= 54 { 23 } else if ext-meta.title.len() <= 100 { 16 } else { 11 })
      row(15mm, text(font: ext-sans, weight: "bold", size: 13pt, tracking: 1pt, ext-label))
      row(26mm, line(length: 100%, stroke: 0.65pt + ink))
      row(title-y, text(weight: "bold", size: adjusted-size * 1pt, ext-meta.title))
      if s.subtitle != "" {
        row(subject-y, text(size: (if s.subtitle.len() < 48 { 22pt } else { 14pt }), s.subtitle))
      }
      row(258mm, line(length: 100%, stroke: 0.65pt + ink))
      row(263mm, text(font: ext-sans, size: 10pt, s.credit))
    }
  })
}
#if ext-cover.layout != "none" { ext-front(ext-cover, ext-opts) }
