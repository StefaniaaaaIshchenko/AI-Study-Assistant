// Читабельні формули: AI пише формули в LaTeX ($...$ у рядку, $$...$$ окремим рядком),
// а тут вони перетворюються на звичайний математичний запис за допомогою KaTeX.
// KaTeX підвантажується лише тоді, коли на сторінці справді є формула.
(() => {
  const CDN = "https://cdnjs.cloudflare.com/ajax/libs/KaTeX/0.16.9/";
  // $$...$$, \[...\], \(...\), $...$ (без пробілу одразу після/перед $, щоб не чіпати ціни на кшталт «$5 і $10»)
  const RE = /(\$\$[\s\S]+?\$\$|\\\[[\s\S]+?\\\]|\\\([\s\S]+?\\\)|\$(?!\s)[^$\n]+?(?<!\s)\$)/g;
  let loading = null;
  const pending = new Set();

  function load() {
    if (window.katex) return Promise.resolve();
    if (loading) return loading;
    const css = document.createElement("link"); css.rel = "stylesheet"; css.href = CDN + "katex.min.css";
    document.head.appendChild(css);
    loading = new Promise((res, rej) => {
      const s = document.createElement("script"); s.src = CDN + "katex.min.js";
      s.onload = res; s.onerror = rej; document.head.appendChild(s);
    });
    return loading;
  }
  function draw(el) {
    try { window.katex.render(el.dataset.tex, el, { displayMode: el.classList.contains("math-block"), throwOnError: false, strict: false }); }
    catch (e) { /* лишається текст формули */ }
  }
  function mathNode(tex, block) {
    const el = document.createElement(block ? "div" : "span");
    el.className = block ? "math math-block" : "math";
    el.dataset.tex = tex.trim();
    el.textContent = tex.trim();   // поки KaTeX вантажиться (або без інтернету) видно сам запис
    if (window.katex) draw(el);
    else { pending.add(el); load().then(() => { pending.forEach(draw); pending.clear(); }).catch(() => {}); }
    return el;
  }
  // Додає в parent текст, у якому формули замінено на гарний запис
  function append(parent, str) {
    str = String(str ?? ""); let last = 0, m;
    RE.lastIndex = 0;
    while ((m = RE.exec(str))) {
      if (m.index > last) parent.append(str.slice(last, m.index));
      const t = m[0];
      if (t.startsWith("$$")) parent.append(mathNode(t.slice(2, -2), true));
      else if (t.startsWith("\\[")) parent.append(mathNode(t.slice(2, -2), true));
      else if (t.startsWith("\\(")) parent.append(mathNode(t.slice(2, -2), false));
      else parent.append(mathNode(t.slice(1, -1), false));
      last = RE.lastIndex;
    }
    if (last < str.length) parent.append(str.slice(last));
    return parent;
  }
  window.MathText = { append, block: (tex) => mathNode(tex, true), css: CDN + "katex.min.css" };
})();
