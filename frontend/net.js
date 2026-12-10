// Захист хостингу InfinityFree: без cookie «__test» сервер замість відповіді API віддає сторінку-перевірку
// (скрипт /aes.js обчислює cookie). Браузер отримує її лише при відкритті сторінки, а живе вона 6 годин —
// тож якщо сторінка взялась із кешу чи довго була відкрита, запит до API «ламався».
// Тут ми самі проходимо цю перевірку (так само, як це робить сторінка хостингу) і повторюємо запит.
(() => {
  const orig = window.fetch.bind(window);
  let solving = null;

  function loadAes() {
    if (window.slowAES) return Promise.resolve();
    return new Promise((res, rej) => {
      const s = document.createElement("script"); s.src = "/aes.js";
      s.onload = res; s.onerror = rej; document.head.appendChild(s);
    });
  }
  async function solve(html) {
    const m = html.match(/toNumbers\("([0-9a-f]+)"\)[\s\S]*?toNumbers\("([0-9a-f]+)"\)[\s\S]*?toNumbers\("([0-9a-f]+)"\)/);
    if (!m) return false;
    await loadAes();
    const nums = (h) => h.match(/../g).map((x) => parseInt(x, 16));
    const hex = (arr) => arr.map((x) => (x < 16 ? "0" : "") + x.toString(16)).join("");
    document.cookie = "__test=" + hex(window.slowAES.decrypt(nums(m[3]), 2, nums(m[1]), nums(m[2]))) + "; max-age=21600; path=/";
    return true;
  }

  window.fetch = async (input, init) => {
    const res = await orig(input, init);
    const url = typeof input === "string" ? input : input.url;
    if (!/api\.php/.test(url) || (res.headers.get("content-type") || "").includes("json")) return res;
    const text = await res.clone().text();
    if (!/slowAES|aes\.js/.test(text)) return res;
    try {
      solving = solving || solve(text);
      const ok = await solving;
      solving = null;
      if (ok) return orig(input, init);   // повторюємо той самий запит уже з cookie
    } catch (e) { solving = null; }
    return res;
  };
})();
