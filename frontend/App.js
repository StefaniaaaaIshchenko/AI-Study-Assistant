// Уся логіка головної сторінки: вхід/вихід, AI-помічник, тест, прогрес, перехід до карток, оцінка сайту
(() => {
  const $ = (id) => document.getElementById(id);
  const API = "../backend/api.php";
  const call = async (action, body) => {
    const r = await fetch(API, { method: "POST", headers: { "Content-Type": "application/json" }, credentials: "same-origin", body: JSON.stringify({ action, ...body }) });
    let data = {}; try { data = await r.json(); } catch (e) {}
    return { ok: r.ok && data.success !== false, status: r.status, data };
  };
  const msgOf = (el, t, kind) => { el.textContent = t; el.className = kind === true ? "err" : kind || ""; };   // kind: true — помилка, "ok" — успіх

  /* ---------- Вхід / вихід ---------- */
  let guestLeft = 0, guestFree = 3, guestDemo = 0;   // безкоштовні AI-запити гостя і пробний тест/картки (рахує сервер)
  async function initAuth() {
    try {
      const { data } = await call("me");
      if (!data.logged_in) { guestLeft = data.guest_left ?? 0; guestFree = data.guest_free ?? 3; guestDemo = data.guest_demo_left ?? 0; return null; }
      const box = $("authBox"); box.replaceChildren();
      const hi = document.createElement("span"); hi.className = "hello"; hi.textContent = "Привіт, " + data.user.name;
      const out = document.createElement("button"); out.type = "button"; out.className = "ghost"; out.textContent = "Вийти";
      out.onclick = async () => { await call("logout"); location.reload(); };
      box.append(hi, out);
      return data.user;
    } catch (e) { return null; }
  }

  // «Спробувати» — і для гостя, і для користувача веде одразу до AI-помічника
  $("tryBtn").onclick = (e) => { e.preventDefault(); $("helper").scrollIntoView({ behavior: "smooth" }); setTimeout(() => $("question").focus(), 400); };

  /* ---------- AI-помічник ---------- */
  const level = () => $("difficulty")?.value || "medium";
  const topic = () => $("question").value.trim();
  const TARGET = { explain: "aiResult", summary: "aiResult", quiz: "aiResult", ask: "aiResult", plan: "studyplan", exam: "studyplan" };
  const TITLES = { explain: "Пояснення", summary: "Конспект", ask: "Відповідь", plan: "План навчання", exam: "Підготовка до іспиту" };
  const aiButtons = () => document.querySelectorAll("[data-mode], #askBtn");
  const isGuest = () => document.body.classList.contains("guest");
  // Скільки питань у тесті: вибране число або «за рівнем» (початковий 5, середній 10, просунутий 15)
  const AUTO_COUNT = { beginner: 5, medium: 10, advanced: 15 };
  const LEVEL_TEXT = { beginner: "прості питання на визначення й базові факти", medium: "питання на розуміння й застосування", advanced: "складні питання: аналіз, задачі, підступні варіанти" };
  const quizCount = () => { const v = $("quizCount").value; return v === "auto" ? AUTO_COUNT[level()] : +v; };
  function updateLevelHint() {
    const v = $("quizCount").value;
    $("levelHint").textContent = `Тест: ${isGuest() ? 5 : quizCount()} питань` + (v === "auto" && !isGuest() ? " (за рівнем)" : "") + ` — ${LEVEL_TEXT[level()]}.`;
  }
  $("difficulty").addEventListener("change", updateLevelHint);
  $("quizCount").addEventListener("change", updateLevelHint);
  function updateQuota() {   // показуємо гостю, скільки безкоштовних запитів лишилось, і вимикаємо те, що вже недоступне
    if (!isGuest()) return;
    const q = $("guestQuota"); q.replaceChildren();
    const reg = document.createElement("a"); reg.href = "register.html"; reg.textContent = "Зареєструйся";
    if (guestLeft > 0 || guestDemo > 0) {
      const parts = [];
      if (guestLeft > 0) parts.push(`${guestLeft} з ${guestFree} запитів (пояснення, конспект, питання)`);
      if (guestDemo > 0) parts.push("1 пробний тест або флеш-картки");
      q.append(`Без входу: ${parts.join(" і ")}. `, reg, ", щоб без обмежень.");
    } else q.append("Сподобалось? ", reg, ", щоб продовжити — це безкоштовно.");
    document.querySelectorAll('[data-mode="explain"], [data-mode="summary"], #askBtn').forEach((b) => (b.disabled = guestLeft <= 0));
    document.querySelectorAll('[data-mode="quiz"], [data-mode="cards"]').forEach((b) => (b.disabled = guestDemo <= 0));
    document.querySelectorAll('[data-mode="plan"], [data-mode="exam"], #subjects, #ownTaskBtn').forEach((b) => (b.disabled = true));   // план — лише з акаунтом
    $("question").disabled = $("difficulty").disabled = guestLeft <= 0 && guestDemo <= 0;
  }

  function say(id, text, kind, login) {   // kind: "" | "err" | "loading"
    const el = $(id); el.className = "ai-out" + (kind ? " " + kind : ""); el.textContent = text;
    if (login) { const a = document.createElement("a"); a.href = "login.html"; a.textContent = " Увійти"; el.appendChild(a); }
  }

  // Безпечний рендер Markdown: лише заголовки, списки, **жирний**, `код`, блоки коду і формули LaTeX; без innerHTML
  const mathText = (parent, str) => (window.MathText ? MathText.append(parent, str) : parent.append(str));
  function inline(parent, str) {
    const re = /(\*\*[^*]+\*\*|`[^`]+`)/g; let last = 0, m;
    while ((m = re.exec(str))) {
      if (m.index > last) mathText(parent, str.slice(last, m.index));
      const bold = m[0].startsWith("**"), n = document.createElement(bold ? "strong" : "code");
      if (bold) mathText(n, m[0].slice(2, -2)); else n.textContent = m[0].slice(1, -1);
      parent.append(n); last = re.lastIndex;
    }
    if (last < str.length) mathText(parent, str.slice(last));
  }
  function renderMd(text) {
    const root = document.createElement("div"); root.className = "md";
    let list = null, type = "", inCode = false, code = [], inMath = false, tex = [];
    for (const raw of text.replace(/\r/g, "").split("\n")) {
      const tl = raw.trim();
      if (inMath) {   // кінець багаторядкової формули $$ … $$
        if (/(\$\$|\\\])$/.test(tl)) { tex.push(tl.replace(/(\$\$|\\\])$/, "")); root.append(window.MathText ? MathText.block(tex.join("\n")) : tex.join("\n")); tex = []; inMath = false; }
        else tex.push(raw);
        continue;
      }
      if (!inCode && /^(\$\$|\\\[)/.test(tl) && !/^(\$\$[\s\S]+\$\$|\\\[[\s\S]+\\\])$/.test(tl)) {   // початок багаторядкової формули
        list = null; inMath = true; tex = [tl.replace(/^(\$\$|\\\[)/, "")]; continue;
      }
      if (raw.trim().startsWith("```")) {
        if (inCode) { const pre = document.createElement("pre"); pre.textContent = code.join("\n"); root.append(pre); code = []; inCode = false; }
        else { list = null; inCode = true; }
        continue;
      }
      if (inCode) { code.push(raw); continue; }
      const line = raw.trim(); let m;
      if (!line) { list = null; continue; }
      if ((m = line.match(/^(#{1,4})\s+(.*)$/))) { list = null; const h = document.createElement(m[1].length <= 2 ? "h3" : "h4"); inline(h, m[2].replace(/\*\*/g, "")); root.append(h); continue; }
      if ((m = line.match(/^([-*•])\s+(.*)$/)) || (m = line.match(/^(\d+)[.)]\s+(.*)$/))) {
        const t = /\d/.test(m[1]) ? "ol" : "ul";
        if (!list || type !== t) { list = document.createElement(t); type = t; root.append(list); }
        const li = document.createElement("li"); inline(li, m[2]); list.append(li); continue;
      }
      list = null; const p = document.createElement("p"); inline(p, line); root.append(p);
    }
    if (inCode && code.length) { const pre = document.createElement("pre"); pre.textContent = code.join("\n"); root.append(pre); }
    return root;
  }
  function savePdf(node, title) {   // друк відповіді в PDF через вікно браузера
    const w = window.open("", "_blank"); if (!w) return;
    w.document.title = title;
    const st = w.document.createElement("style");
    st.textContent = "body{font:16px/1.6 Georgia,serif;max-width:720px;margin:40px auto;padding:0 20px;color:#111}h1{font-size:24px}h3,h4{margin:1.2em 0 .4em}pre,code{background:#f2f2f2;font-family:Menlo,monospace}pre{padding:12px;white-space:pre-wrap}";
    w.document.head.append(st);
    if (window.MathText) { const k = w.document.createElement("link"); k.rel = "stylesheet"; k.href = MathText.css; w.document.head.append(k); }   // стилі формул
    const h = w.document.createElement("h1"); h.textContent = title;
    w.document.body.append(h, w.document.importNode(node, true));
    w.focus(); setTimeout(() => w.print(), 400);   // даємо підвантажитися стилям формул
  }
  function showAnswer(id, text, mode, t) {
    const el = $(id); el.className = "ai-out"; el.replaceChildren();
    const content = renderMd(text);
    const tools = document.createElement("div"); tools.className = "ai-tools";
    const copy = document.createElement("button"); copy.type = "button"; copy.className = "ghost"; copy.textContent = "Копіювати";
    copy.onclick = async () => { try { await navigator.clipboard.writeText(text); copy.textContent = "Скопійовано"; } catch (e) { copy.textContent = "Не вдалося скопіювати"; } setTimeout(() => (copy.textContent = "Копіювати"), 1800); };
    const pdf = document.createElement("button"); pdf.type = "button"; pdf.className = "ghost"; pdf.textContent = "Зберегти в PDF";
    pdf.onclick = () => savePdf(content, (TITLES[mode] || "Відповідь") + (t ? ": " + t : ""));
    tools.append(copy, pdf); el.append(content, tools);
  }

  async function run(mode) {
    const target = TARGET[mode];
    const t = target === "studyplan" ? ($("subjects").value.trim() || topic()) : topic();
    const useMat = selected.length;   // якщо матеріали обрано, AI спирається на них
    if (!t && !useMat) { say(target, target === "studyplan" ? "Впиши предмети, які вчиш, або обери матеріал." : "Спочатку впиши тему або питання в поле вище або обери матеріал.", "err"); if (target !== "studyplan") $("question").focus(); return; }
    aiButtons().forEach((b) => (b.disabled = true));   // без повторних кліків, поки AI думає
    say(target, mode === "quiz" ? `AI складає тест (${isGuest() ? 5 : quizCount()} питань)…` : "AI думає…", "loading");
    try {
      const { ok, status, data } = await call("ai", { mode, topic: t, level: level(), material_ids: selIds(), count: quizCount() });
      if (data.guest_left !== undefined) guestLeft = data.guest_left;
      if (data.guest_demo_left !== undefined) guestDemo = data.guest_demo_left;
      if (data.need_login) { say(target, data.message + " "); const a = document.createElement("a"); a.href = "register.html"; a.textContent = "Зареєструватися"; $(target).append(a); return; }
      if (status === 401) return say(target, data.message, "err", true);
      if (!ok) return say(target, data.message || "Не вдалося отримати відповідь. Спробуй ще раз.", "err");
      if (mode === "quiz" ? !Array.isArray(data.questions) : typeof data.text !== "string") return say(target, "Сервер відповів незрозуміло. Онови сторінку й спробуй ще раз.", "err");
      if (data.history_id) loadHistory();   // відповідь уже збережена в «Мої теми»
      if (mode === "quiz") { say(target, `Тест готовий: ${data.questions.length} питань, він нижче.`); startQuiz(data.questions, t || selNames()); }
      else showAnswer(target, data.text, mode, t || selNames());
    } catch (e) { console.error(e); say(target, e instanceof TypeError && /fetch|network|load/i.test(e.message) ? "Немає зв'язку із сервером. Перевір інтернет і спробуй ще раз." : "Щось пішло не так. Онови сторінку й спробуй ще раз.", "err"); }
    finally { aiButtons().forEach((b) => (b.disabled = false)); updateQuota(); }
  }

  document.addEventListener("click", (e) => {
    const btn = e.target.closest("button"); if (!btn) return;
    if (btn.id === "askBtn") return run("ask");
    const mode = btn.dataset.mode; if (!mode) return;
    if (mode === "plan") return createPlan();   // план — окремий інтерактивний блок із завданнями
    if (mode === "cards") {   // картки — на окремій сторінці
      const t = topic() || $("subjects")?.value.trim() || selNames();
      if (!t) { say("aiResult", "Спочатку впиши тему або обери матеріал, за яким зробити картки.", "err"); $("question").focus(); return; }
      sessionStorage.setItem("fcRequest", JSON.stringify({ topic: t, level: level(), material_ids: selIds() }));
      location.href = "flashcards.html"; return;
    }
    run(mode);
  });
  // Enter — надіслати питання, Shift+Enter — новий рядок
  $("question").addEventListener("keydown", (e) => {
    if (e.key === "Enter" && !e.shiftKey && !e.isComposing) { e.preventDefault(); if (!$("askBtn").disabled) run("ask"); }
  });

  /* ---------- Меню на мобільному ---------- */
  $("burger").addEventListener("click", () => {
    const open = document.body.classList.toggle("nav-open");
    $("burger").setAttribute("aria-expanded", open);
  });
  $("mainNav").addEventListener("click", (e) => { if (e.target.closest("a")) { document.body.classList.remove("nav-open"); $("burger").setAttribute("aria-expanded", "false"); } });

  /* ---------- Навчальні матеріали ---------- */
  const PDFJS = "https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/";
  const MAX_SEL = 5;
  let selected = [];   // обрані матеріали: [{ id, name }]
  try { selected = (JSON.parse(sessionStorage.getItem("materials")) || []).filter((m) => m && +m.id); } catch (e) {}
  const selIds = () => selected.map((m) => +m.id);
  const selNames = () => selected.map((m) => m.name).join(", ");
  const matMsg = (t, err) => msgOf($("matMsg"), t, err);

  function loadPdfJs() {   // бібліотека PDF підвантажується лише тоді, коли вона потрібна
    if (window.pdfjsLib) return Promise.resolve(window.pdfjsLib);
    return new Promise((res, rej) => {
      const sc = document.createElement("script"); sc.src = PDFJS + "pdf.min.js";
      sc.onload = () => { window.pdfjsLib.GlobalWorkerOptions.workerSrc = PDFJS + "pdf.worker.min.js"; res(window.pdfjsLib); };
      sc.onerror = () => rej(new Error("Не вдалося завантажити модуль читання PDF. Перевір інтернет."));
      document.head.appendChild(sc);
    });
  }
  async function readFile(file) {   // повертає { text, pages }
    if (/\.txt$/i.test(file.name) || file.type === "text/plain") return { text: await file.text(), pages: 0 };
    const lib = await loadPdfJs();
    const pdf = await lib.getDocument({ data: await file.arrayBuffer() }).promise;
    const n = Math.min(pdf.numPages, 300); let text = "";
    for (let i = 1; i <= n; i++) {
      matMsg(`Читаю сторінку ${i} з ${n}…`);
      const tc = await (await pdf.getPage(i)).getTextContent();
      text += tc.items.map((it) => it.str + (it.hasEOL ? "\n" : " ")).join("") + "\n\n";
    }
    return { text: text.replace(/[ \t]+/g, " ").replace(/\n{3,}/g, "\n\n").trim(), pages: pdf.numPages };
  }

  function showSelection() {   // підсвічуємо обрані матеріали і пишемо в помічнику, з чим працюємо
    sessionStorage.setItem("materials", JSON.stringify(selected));
    const u = $("matUsing"); u.replaceChildren();
    if (selected.length) {
      u.append(selected.length === 1 ? "Працюємо з матеріалом: " : `Працюємо з матеріалами (${selected.length}): `);
      selected.forEach((m, i) => { if (i) u.append(", "); const b = document.createElement("b"); b.textContent = m.name; u.append(b); });
      u.append(". Тему можна уточнити в полі вище або залишити порожньою.");
    } else u.textContent = "Матеріал не обрано: AI відповідає за темою з поля вище.";
    $("matList").querySelectorAll("li").forEach((li) => {
      const on = selIds().includes(+li.dataset.id);
      li.classList.toggle("active", on);
      const cb = li.querySelector("input"); if (cb) cb.checked = on;
    });
  }
  function toggleMaterial(m, on) {
    selected = selected.filter((x) => +x.id !== +m.id);
    if (on) {
      if (selected.length >= MAX_SEL) { matMsg(`Можна обрати до ${MAX_SEL} матеріалів одночасно.`, true); showSelection(); return; }
      selected.push({ id: +m.id, name: m.name });
    }
    matMsg(""); showSelection();
  }

  async function loadMaterials(logged) {
    const ul = $("matList"); ul.replaceChildren();
    if (!logged) { selected = []; showSelection(); return; }
    const { ok, data } = await call("mat_list");
    if (!ok) return matMsg(data.message || "Не вдалося завантажити список матеріалів", true);
    if (!data.materials.length) { const li = document.createElement("li"); li.className = "empty"; li.textContent = "Ще немає матеріалів. Завантаж перший файл вище."; ul.appendChild(li); }
    data.materials.forEach((m) => {
      const li = document.createElement("li"); li.dataset.id = m.id;
      const lb = document.createElement("label"), r = document.createElement("input"), nm = document.createElement("strong");
      r.type = "checkbox"; r.checked = selIds().includes(+m.id); r.onchange = () => toggleMaterial(m, r.checked);
      nm.textContent = m.name; lb.append(r, nm);
      if (+m.id) {
        const info = document.createElement("small");
        info.textContent = (m.pages ? m.pages + " стор. · " : "") + (m.chars < 1000 ? m.chars + " символів" : Math.round(m.chars / 1000) + " тис. символів");
        lb.appendChild(info);
      }
      li.appendChild(lb);
      if (+m.id) {
        const del = document.createElement("button"); del.type = "button"; del.className = "ghost"; del.textContent = "Видалити";
        del.onclick = async () => {
          if (!confirm("Видалити матеріал «" + m.name + "»?")) return;
          await call("mat_delete", { material_id: m.id });
          selected = selected.filter((x) => +x.id !== +m.id);
          loadMaterials(true);
        };
        li.appendChild(del);
      }
      ul.appendChild(li);
    });
    selected = selected.filter((x) => data.materials.some((m) => +m.id === +x.id));   // прибираємо видалені
    showSelection();
  }

  // Завантаження файлів: можна перетягнути або обрати кілька, і докидати нові, поки йде завантаження — вони стають у чергу
  const dz = $("dropzone"), queue = [];
  let busy = false, doneCount = 0, totalCount = 0;
  const idleText = "або натисни, щоб обрати файли (до 20 МБ кожен). Завантаження почнеться одразу, можна докидати ще.";
  const setDz = (t, active) => { $("dropName").textContent = t; dz.classList.toggle("has-file", !!active); };
  function addFiles(list) {
    if (document.body.classList.contains("guest")) return;
    const files = [...list];
    const bad = files.filter((f) => !/\.(pdf|txt)$/i.test(f.name) || f.size > 20 * 1024 * 1024);
    const good = files.filter((f) => !bad.includes(f));
    if (bad.length) matMsg("Пропущено: " + bad.map((f) => f.name).join(", ") + " — підтримуються PDF і TXT до 20 МБ.", true);
    if (!good.length) return;
    queue.push(...good); totalCount += good.length;
    if (!busy) processQueue();
    else setDz(`Завантажую… у черзі ще ${queue.length}`, true);
  }
  async function processQueue() {
    busy = true; const errors = [], added = [];
    while (queue.length) {
      const file = queue.shift(), name = file.name.replace(/\.(pdf|txt)$/i, ""), n = doneCount + 1;
      setDz(`Файл ${n} з ${totalCount}: ${file.name}` + (queue.length ? ` · у черзі ще ${queue.length}` : ""), true);
      try {
        matMsg(`Читаю «${name}»…`);
        const { text, pages } = await readFile(file);
        if (text.length < 20) { errors.push(`«${name}»: немає тексту (схоже, це скан)`); continue; }
        matMsg(`Зберігаю «${name}»…`);
        const { ok, status, data } = await call("mat_save", { name, content: text.slice(0, 300000), pages });
        if (status === 401) { errors.push("увійди в акаунт, щоб завантажувати матеріали"); queue.length = 0; break; }
        if (!ok) { errors.push(`«${name}»: ${data.message || "не вдалося зберегти"}`); continue; }
        added.push({ id: +data.material_id, name });
      } catch (err) { errors.push(`«${name}»: ${err.message || "не вдалося прочитати файл"}`); }
      finally { doneCount++; }
    }
    // щойно завантажені матеріали одразу позначаємо обраними (у межах ліміту)
    added.forEach((m) => { if (selected.length < MAX_SEL && !selIds().includes(m.id)) selected.push(m); });
    await loadMaterials(true);
    if (errors.length) matMsg((added.length ? `Збережено: ${added.length}. ` : "") + "Не вдалося: " + errors.join("; ") + ".", true);
    else matMsg(added.length === 1 ? "Матеріал збережено ✓" : `Збережено матеріалів: ${added.length} ✓`, "ok");
    busy = false; doneCount = totalCount = 0; $("matFile").value = ""; setDz(idleText, false);
  }
  $("matFile").addEventListener("change", (e) => addFiles(e.target.files));
  ["dragenter", "dragover"].forEach((ev) => dz.addEventListener(ev, (e) => { e.preventDefault(); dz.classList.add("over"); }));
  ["dragleave", "drop"].forEach((ev) => dz.addEventListener(ev, (e) => { e.preventDefault(); dz.classList.remove("over"); }));
  dz.addEventListener("drop", (e) => { if (e.dataTransfer.files.length) addFiles(e.dataTransfer.files); });

  /* ---------- Мої теми (історія) ---------- */
  const MODE_NAMES = { explain: "Пояснення", summary: "Конспект", ask: "Відповідь", quiz: "Тест", plan: "План", exam: "Іспит" };
  const LEVEL_NAMES = { beginner: "початковий", medium: "середній", advanced: "просунутий" };
  let histItems = [], histShown = 10, histTimer = 0;
  const fmtDate = (s) => { const d = new Date(String(s).replace(" ", "T")); return isNaN(d) ? "" : d.toLocaleDateString("uk-UA", { day: "numeric", month: "short" }) + ", " + d.toLocaleTimeString("uk-UA", { hour: "2-digit", minute: "2-digit" }); };
  async function loadHistory() {
    if (isGuest()) return;
    const { ok, data } = await call("hist_list", { q: $("histSearch").value });
    if (!ok) return;
    histItems = data.items; renderHistory();
  }
  function renderHistory() {
    const ul = $("histList"); ul.replaceChildren();
    if (!histItems.length) {
      const li = document.createElement("li"); li.className = "empty";
      li.textContent = $("histSearch").value ? "Нічого не знайдено." : "Поки порожньо. Попроси AI щось пояснити — і тема з'явиться тут.";
      ul.appendChild(li);
    }
    histItems.slice(0, histShown).forEach((h) => {
      const li = document.createElement("li");
      const open = document.createElement("button"); open.type = "button"; open.className = "hist-open";
      const tag = document.createElement("span"); tag.className = "hist-tag"; tag.textContent = MODE_NAMES[h.mode] || h.mode;
      const nm = document.createElement("strong"); nm.textContent = h.title;
      const meta = document.createElement("small"); meta.textContent = fmtDate(h.created_at) + " · " + (LEVEL_NAMES[h.level] || "");
      open.append(tag, nm, meta); open.onclick = () => openHistory(h.id);
      const del = document.createElement("button"); del.type = "button"; del.className = "ghost hist-del"; del.textContent = "Видалити";
      del.setAttribute("aria-label", "Видалити «" + h.title + "»");
      del.onclick = async () => {
        if (!confirm("Видалити «" + h.title + "» з моїх тем?")) return;
        await call("hist_delete", { id: h.id }); histItems = histItems.filter((x) => x.id !== h.id); renderHistory();
      };
      li.append(open, del); ul.appendChild(li);
    });
    $("histMore").hidden = histItems.length <= histShown;
  }
  async function openHistory(id) {
    const { ok, data } = await call("hist_get", { id });
    if (!ok) return alert(data.message || "Не вдалося відкрити");
    const h = data.item;
    if (h.mode === "quiz") { startQuiz(h.questions, h.title); return; }
    if (h.mode === "plan") {   // новий план — відкриваємо інтерактивний план із завданнями
      let pid = 0; try { pid = JSON.parse(h.content).plan_id || 0; } catch (e) {}
      if (pid) { await loadPlan(pid); $("planBox").scrollIntoView({ behavior: "smooth", block: "start" }); return; }
    }
    const target = TARGET[h.mode] || "aiResult";
    showAnswer(target, h.content, h.mode, h.title);
    $(target).scrollIntoView({ behavior: "smooth", block: "start" });
  }
  $("histMore").onclick = () => { histShown += 10; renderHistory(); };
  $("histSearch").addEventListener("input", () => { clearTimeout(histTimer); histTimer = setTimeout(() => { histShown = 10; loadHistory(); }, 300); });

  /* ---------- Тест і прогрес ---------- */
  let current = { qs: [], topic: "" };
  function startQuiz(qs, t) {
    current = { qs, topic: t, saved: false }; $("finish-quiz").disabled = false;
    const box = $("quiz"); box.replaceChildren(); $("result-section").hidden = true;
    qs.forEach((q, i) => {
      const f = document.createElement("fieldset"); f.className = "q";
      const lg = document.createElement("legend"); mathText(lg, (i + 1) + ". " + q.q); f.appendChild(lg);
      q.options.forEach((o, j) => {
        const l = document.createElement("label"), r = document.createElement("input");
        r.type = "radio"; r.name = "q" + i; r.value = j; l.append(r, " "); mathText(l, o); f.appendChild(l);
      });
      box.appendChild(f);
    });
    $("quiz-section").hidden = false; $("quiz-section").scrollIntoView({ behavior: "smooth" });
  }
  function showProgress(d) {   // тести + виконання плану (загалом і по темах)
    if (d.tests > 0) { $("testsDone").textContent = d.tests; $("testsAvg").textContent = d.average + "%"; $("progressStats").hidden = false; }
    const p = d.plan;
    $("planProgress").hidden = !p;
    if (p) {
      $("planPct").textContent = p.percent + "%"; $("planBar").style.width = p.percent + "%";
      $("planBarWrap").setAttribute("aria-valuenow", p.percent);
      $("planCount").textContent = `«${p.title}»: виконано ${p.done} з ${p.total} завдань`;
      const ul = $("topicProgress"); ul.replaceChildren(); ul.parentNode.querySelector(".tp-more")?.remove();
      p.topics.forEach((t) => {
        const li = document.createElement("li");
        const row = document.createElement("div"); row.className = "tp-row";
        const nm = document.createElement("span"); nm.className = "tp-name"; nm.textContent = t.topic;
        const pc = document.createElement("b"); pc.textContent = t.percent + "%";
        row.append(nm, pc);
        const bar = document.createElement("div"); bar.className = "bar small"; const i = document.createElement("i"); i.style.width = t.percent + "%"; bar.append(i);
        const sub = document.createElement("small"); sub.textContent = `${t.done} з ${t.total}` + (t.avg_score !== null ? ` · середній бал ${t.avg_score}` : "");
        li.append(row, bar, sub); ul.append(li);
      });
      // багато тем — показуємо перші 5, решту за кнопкою, щоб блок не розтягувався
      const items = [...ul.children];
      if (items.length > 5) {
        items.slice(5).forEach((li) => (li.hidden = true));
        const more = document.createElement("button"); more.type = "button"; more.className = "ghost tp-more"; more.textContent = `Усі теми (${items.length})`;
        more.onclick = () => { items.forEach((li) => (li.hidden = false)); more.remove(); };
        ul.after(more);
      }
    }
    $("progressHint").hidden = d.tests > 0 || !!p;
  }
  async function refreshProgress() {
    if (isGuest()) return;
    const { ok, data } = await call("progress_get", { plan_id: plan?.id || 0 });
    if (ok) showProgress(data);
  }

  /* ---------- Файли до відповіді: фото (стискаємо), PDF (текст або сторінки-картинки), код/текст ---------- */
  const CODE_EXT = "txt,md,py,sql,js,ts,jsx,tsx,java,c,h,cpp,hpp,cs,php,html,css,json,xml,yml,yaml,kt,swift,go,rb,rs,sh,r,m,ipynb,csv";
  const ANSWER_ACCEPT = "image/*,.pdf," + CODE_EXT.split(",").map((e) => "." + e).join(",");
  function canvasJpeg(src, w, h) {
    const k = Math.min(1, 1600 / Math.max(w, h)), c = document.createElement("canvas");
    c.width = Math.round(w * k); c.height = Math.round(h * k);
    const g = c.getContext("2d"); g.fillStyle = "#fff"; g.fillRect(0, 0, c.width, c.height); g.drawImage(src, 0, 0, c.width, c.height);
    return c.toDataURL("image/jpeg", 0.85);
  }
  async function readAnswerFile(f) {
    const ext = (f.name.split(".").pop() || "").toLowerCase();
    if (f.size > 25 * 1024 * 1024) throw new Error("файл більший за 25 МБ");
    if (f.type.startsWith("image/")) {
      let bmp;
      try { bmp = await createImageBitmap(f); } catch (e) { throw new Error("цей формат фото не відкривається — збережи як JPG або PNG"); }
      return [{ kind: "image", name: f.name, data: canvasJpeg(bmp, bmp.width, bmp.height) }];
    }
    if (ext === "pdf") {
      const lib = await loadPdfJs();
      const pdf = await lib.getDocument({ data: await f.arrayBuffer() }).promise;
      let text = "";
      for (let i = 1; i <= Math.min(pdf.numPages, 30); i++) text += (await (await pdf.getPage(i)).getTextContent()).items.map((it) => it.str + (it.hasEOL ? "\n" : " ")).join("") + "\n";
      text = text.replace(/[ \t]+/g, " ").trim();
      if (text.length > 40) return [{ kind: "text", name: f.name, text: text.slice(0, 15000) }];
      const out = [];   // скан без тексту — перші сторінки як картинки
      for (let i = 1; i <= Math.min(pdf.numPages, 4); i++) {
        const page = await pdf.getPage(i), vp = page.getViewport({ scale: 1.6 }), c = document.createElement("canvas");
        c.width = vp.width; c.height = vp.height; await page.render({ canvasContext: c.getContext("2d"), viewport: vp }).promise;
        out.push({ kind: "image", name: `${f.name}, с. ${i}`, data: canvasJpeg(c, c.width, c.height) });
      }
      return out;
    }
    if (CODE_EXT.split(",").includes(ext) || f.type.startsWith("text/")) return [{ kind: "text", name: f.name, text: (await f.text()).slice(0, 15000) }];
    throw new Error("підтримуються фото, PDF і текстові файли/код");
  }

  /* ---------- Своє завдання на перевірку ---------- */
  $("ownTaskBtn").onclick = () => { $("ownTaskForm").hidden = !$("ownTaskForm").hidden; if (!$("ownTaskForm").hidden) $("ownTask").focus(); };
  $("ownCancel").onclick = () => { $("ownTaskForm").hidden = true; };
  $("ownTaskForm").addEventListener("submit", async (e) => {
    e.preventDefault();
    const task = $("ownTask").value.trim();
    if (task.length < 5) return msgOf($("ownMsg"), "Впиши умову завдання.", true);
    const btn = e.submitter || $("ownTaskForm").querySelector("button[type=submit]"); btn.disabled = true;
    const { ok, status, data } = await call("plan_add_task", { plan_id: plan?.id || 0, topic: $("ownTopic").value, task, level: level() });
    btn.disabled = false;
    if (status === 401) return msgOf($("ownMsg"), "Увійди в акаунт, щоб додавати завдання.", true);
    if (!ok) return msgOf($("ownMsg"), data.message || "Не вдалося додати завдання", true);
    msgOf($("ownMsg"), ""); $("ownTask").value = ""; $("ownTaskForm").hidden = true;
    plan = data.plan; const l = await call("plan_list"); planList = l.ok ? l.data.plans : [];
    renderPlan(); refreshProgress();
    const card = $("planBox").querySelector(`.task[data-id="${data.task_id}"]`);
    if (card) { card.scrollIntoView({ behavior: "smooth", block: "center" }); card.querySelector(".task-actions button")?.click(); }
  });

  /* ---------- План навчання із завданнями, які перевіряє AI ---------- */
  let plan = null, planList = [];
  const STATUS = { todo: "До виконання", retry: "Не зараховано", done: "Зараховано" };
  const mk = (tag, cls, text) => { const e = document.createElement(tag); if (cls) e.className = cls; if (text !== undefined) e.textContent = text; return e; };
  async function loadPlan(id) {
    const { ok, data } = await call("plan_get", { id: id || 0 });
    if (!ok) return;
    plan = data.plan;
    const l = await call("plan_list"); planList = l.ok ? l.data.plans : [];
    renderPlan(); refreshProgress();
  }
  async function createPlan() {
    const t = $("subjects").value.trim() || topic();
    if (!t && !selected.length) { say("studyplan", "Впиши предмети, які вчиш, або обери матеріал.", "err"); $("subjects").focus(); return; }
    const btns = document.querySelectorAll('[data-mode="plan"], [data-mode="exam"]'); btns.forEach((b) => (b.disabled = true));
    say("studyplan", "AI складає план із завданнями… Це може зайняти до пів хвилини.", "loading");
    try {
      const { ok, status, data } = await call("plan_create", { topic: t, level: level(), material_ids: selIds() });
      if (status === 401) return say("studyplan", data.message, "err", true);
      if (!ok) return say("studyplan", data.message || "Не вдалося скласти план. Спробуй ще раз.", "err");
      $("studyplan").replaceChildren(); $("studyplan").className = "";
      plan = data.plan;
      const l = await call("plan_list"); planList = l.ok ? l.data.plans : [];
      renderPlan(); refreshProgress(); loadHistory();
      $("planBox").scrollIntoView({ behavior: "smooth", block: "start" });
    } catch (e) { say("studyplan", "Немає зв'язку із сервером. Перевір інтернет і спробуй ще раз.", "err"); }
    finally { btns.forEach((b) => (b.disabled = false)); }
  }
  function planHeader() {
    const s = plan.stats, head = mk("div", "plan-head");
    const top = mk("div", "plan-top");
    top.append(mk("h3", "", plan.title));
    const tools = mk("div", "plan-tools");
    if (planList.length > 1) {
      const sel = mk("select"); sel.setAttribute("aria-label", "Інший план");
      planList.forEach((p) => { const o = mk("option", "", `${p.title} — ${p.total ? Math.round(p.done / p.total * 100) : 0}%`); o.value = p.id; o.selected = +p.id === plan.id; sel.append(o); });
      sel.onchange = () => loadPlan(+sel.value); tools.append(sel);
    }
    const del = mk("button", "ghost", "Видалити план"); del.type = "button";
    del.onclick = async () => {
      if (!confirm(`Видалити план «${plan.title}» разом з усіма відповідями?`)) return;
      await call("plan_delete", { id: plan.id }); plan = null; await loadPlan(0);
      if (!plan) { $("planBox").replaceChildren(); refreshProgress(); }
    };
    tools.append(del); top.append(tools);
    const bar = mk("div", "bar"); const i = mk("i"); i.style.width = s.percent + "%"; bar.append(i);
    head.append(top, bar, mk("small", "plan-sum", `Виконано ${s.done} з ${s.total} завдань · ${s.percent}%. Завдання зараховується від 60 балів.`));
    return head;
  }
  function buildTask(t) {
    const card = mk("article", "task " + t.status); card.dataset.id = t.id;
    const hd = mk("div", "task-hd");
    hd.append(mk("span", "task-topic", t.topic));
    const ttl = mk("strong", "task-title"); mathText(ttl, t.title); hd.append(ttl);
    hd.append(mk("span", "task-status", STATUS[t.status] + (t.score !== null ? ` · ${t.score}/100` : "")));
    const txt = mk("p", "task-text"); mathText(txt, t.task);
    const help = mk("div", "task-help"), fb = mk("div", "task-fb");
    if (t.feedback) { fb.append(mk("b", "", `Перевірка AI · ${t.score}/100`)); fb.append(renderMd(t.feedback)); }
    const editor = mk("div", "task-editor"); editor.hidden = true;
    const ta = mk("textarea"); ta.rows = 5; ta.placeholder = "Напиши відповідь своїми словами: пояснення, розв'язок, код… Або додай фото розв'язку з зошита, PDF чи файл із кодом. Фото можна й вставити (Cmd/Ctrl + V)."; ta.value = (t.answer || "").replace(/\n*\[До відповіді додано фото\/скани: \d+\]$/, "");
    ta.setAttribute("aria-label", "Відповідь на завдання: " + t.title);
    const send = mk("button", "", "Перевірити"); send.type = "button";
    const fileIn = mk("input"); fileIn.type = "file"; fileIn.multiple = true; fileIn.className = "visually-hidden"; fileIn.accept = ANSWER_ACCEPT;
    const attach = mk("label", "btn ghost attach-btn", "📎 Додати файл чи фото"); attach.append(fileIn);
    const chips = mk("ul", "att-list");
    const msg = mk("p", "task-msg"); msg.setAttribute("role", "status");
    const atts = [];   // прикріплене: { kind: "image" | "text", name, data | text }
    const drawChips = () => {
      chips.replaceChildren(...atts.map((a, i) => {
        const li = mk("li", "att " + a.kind);
        if (a.kind === "image") { const im = mk("img"); im.src = a.data; im.alt = ""; li.append(im); }
        li.append(mk("span", "", a.name));
        const x = mk("button", "ghost", "×"); x.type = "button"; x.setAttribute("aria-label", "Прибрати " + a.name);
        x.onclick = () => { atts.splice(i, 1); drawChips(); }; li.append(x); return li;
      }));
    };
    const addFiles = async (files) => {
      for (const f of files) {
        try {
          msgOf(msg, `Готую «${f.name}»…`);
          const got = await readAnswerFile(f);
          for (const a of got) {
            if (a.kind === "image" && atts.filter((x) => x.kind === "image").length >= 4) { msgOf(msg, "Можна додати до 4 фото чи сторінок.", true); break; }
            atts.push(a);
          }
          msgOf(msg, "");
        } catch (e) { msgOf(msg, `«${f.name}»: ${e.message}`, true); }
      }
      drawChips();
    };
    fileIn.onchange = () => { addFiles([...fileIn.files]); fileIn.value = ""; };
    ta.addEventListener("paste", (e) => { const fs = [...(e.clipboardData?.files || [])].filter((f) => f.type.startsWith("image/")); if (fs.length) { e.preventDefault(); addFiles(fs); } });
    ["dragover", "dragenter"].forEach((ev) => editor.addEventListener(ev, (e) => { e.preventDefault(); editor.classList.add("over"); }));
    ["dragleave", "drop"].forEach((ev) => editor.addEventListener(ev, (e) => { e.preventDefault(); editor.classList.remove("over"); }));
    editor.addEventListener("drop", (e) => { if (e.dataTransfer.files.length) addFiles([...e.dataTransfer.files]); });
    const row = mk("div", "task-send"); row.append(send, attach);
    editor.append(ta, chips, row, msg);
    const acts = mk("div", "task-actions");
    const doBtn = mk("button", "", t.status === "done" ? "Відповісти ще раз" : t.status === "retry" ? "Спробувати ще раз" : "Виконати"); doBtn.type = "button";
    if (t.status === "done") doBtn.className = "ghost";
    const exBtn = mk("button", "ghost", "Пояснити тему"); exBtn.type = "button";
    acts.append(doBtn, exBtn);
    doBtn.onclick = () => { editor.hidden = !editor.hidden; if (!editor.hidden) ta.focus(); };
    exBtn.onclick = async () => {
      exBtn.disabled = true; help.replaceChildren(mk("p", "hint", "AI пояснює тему…"));
      const { ok, data } = await call("ai", { mode: "explain", topic: `${t.topic}: ${t.title}`, level: plan.level || level() });
      help.replaceChildren(ok ? renderMd(data.text) : mk("p", "err", data.message || "Не вдалося отримати пояснення"));
      exBtn.disabled = false; if (ok) loadHistory();
    };
    send.onclick = async () => {
      const texts = atts.filter((a) => a.kind === "text"), images = atts.filter((a) => a.kind === "image").map((a) => a.data);
      const answer = [ta.value.trim(), ...texts.map((a) => `--- Файл «${a.name}» ---\n${a.text}`)].filter(Boolean).join("\n\n");
      if (answer.length < 5 && !images.length) { msgOf(msg, "Напиши відповідь або додай фото чи файл із розв'язком.", true); return; }
      if (answer.length > 20000) { msgOf(msg, "Задовго: максимум 20 000 символів разом із файлами.", true); return; }
      send.disabled = true; msgOf(msg, images.length ? "AI читає фото й перевіряє відповідь…" : "AI перевіряє відповідь…");
      try {
        const { ok, data } = await call("plan_check", { task_id: t.id, answer, images });
        if (!ok) { msgOf(msg, data.message || "Не вдалося перевірити. Спробуй ще раз.", true); return; }
        plan = data.plan;
        const nt = plan.tasks.find((x) => x.id === t.id), fresh = buildTask(nt);
        const r = fresh.querySelector(".task-fb");
        r.replaceChildren(mk("b", data.passed ? "ok" : "bad", (data.passed ? "Зараховано ✓ " : "Поки не зараховано · ") + `${data.score}/100`), renderMd(data.feedback));
        card.replaceWith(fresh);
        $("planBox").querySelector(".plan-head").replaceWith(planHeader());
        refreshProgress();
      } catch (e) { msgOf(msg, "Немає зв'язку із сервером.", true); }
      finally { send.disabled = false; }
    };
    card.append(hd, txt, acts, help, editor, fb);
    return card;
  }
  function renderPlan() {
    const box = $("planBox"); box.replaceChildren();
    if (!plan) return;
    box.append(planHeader());
    const days = {};
    plan.tasks.forEach((t) => { (days[t.day] = days[t.day] || { focus: t.focus, tasks: [] }).tasks.push(t); });
    Object.keys(days).map(Number).sort((a, b) => (a || 999) - (b || 999)).forEach((d) => {   // день 0 — власні завдання, наприкінці
      const day = mk("div", "plan-day");
      const done = days[d].tasks.every((t) => t.status === "done");
      const h = mk("h4", "", (d ? `День ${d}` : "Мої завдання") + (done ? " ✓" : "")); day.append(h);
      if (d && days[d].focus) { const f = mk("p", "day-focus"); mathText(f, days[d].focus); day.append(f); }
      days[d].tasks.forEach((t) => day.append(buildTask(t)));
      box.append(day);
    });
  }
  $("finish-quiz").addEventListener("click", async () => {
    if (current.saved || !current.qs.length) return;
    const unanswered = current.qs.filter((q, i) => !document.querySelector(`input[name="q${i}"]:checked`)).length;
    if (unanswered && !confirm(`Без відповіді залишилось питань: ${unanswered}. Завершити тест?`)) return;
    current.saved = true; $("finish-quiz").disabled = true;
    $("quiz").querySelectorAll("input").forEach((r) => (r.disabled = true));
    let correct = 0;
    current.qs.forEach((q, i) => {
      const sel = document.querySelector(`input[name="q${i}"]:checked`), fs = $("quiz").children[i];
      fs.querySelector(".fb")?.remove();
      const ok = sel && +sel.value === q.correct; if (ok) correct++;
      const fb = document.createElement("p"); fb.className = "fb";
      fb.className = "fb " + (ok ? "ok" : "bad");
      mathText(fb, (ok ? "Правильно. " : "Неправильно. Правильна відповідь: " + q.options[q.correct] + ". ") + (q.explanation || "")); fs.appendChild(fb);
      fs.querySelectorAll("label").forEach((l, j) => { if (j === q.correct) l.classList.add("right"); else if (sel && +sel.value === j) l.classList.add("wrong"); });
    });
    const total = current.qs.length;
    $("correct").textContent = correct + " з " + total; $("score").textContent = Math.round(correct / total * 100) + "%";
    $("result-section").hidden = false;
    $("quizSaveNote")?.remove();
    if (isGuest()) {   // гостю результат не зберігається — кажемо про це прямо
      const p = document.createElement("p"); p.id = "quizSaveNote"; p.className = "hint";
      const a = document.createElement("a"); a.href = "register.html"; a.textContent = "Зареєструйся";
      p.append("Результат не збережено. ", a, ", щоб зберігати результати тестів і бачити свій прогрес.");
      $("result-section").append(p); return;
    }
    const { ok, data } = await call("progress_save", { correct, total, topic: current.topic, plan_id: plan?.id || 0 }); if (ok) showProgress(data);
  });

  /* ---------- Оцінка сайту ---------- */
  let value = 0;
  const paint = (v) => $("stars").querySelectorAll("button").forEach((b) => { b.classList.toggle("on", +b.dataset.v <= v); b.setAttribute("aria-checked", +b.dataset.v === v); });
  $("stars").addEventListener("click", (e) => { const b = e.target.closest("button"); if (b) { value = +b.dataset.v; paint(value); } });
  function showRating(d) {   // показуємо лише власну оцінку користувача, щоб він міг її змінити
    if (d && d.mine && !value) { value = d.mine.stars; paint(value); $("rateComment").value = d.mine.comment || ""; }
  }
  $("rateSend").addEventListener("click", async () => {
    if (!value) return msgOf($("rateMsg"), "Обери оцінку від 1 до 5 зірок", true);
    const { ok, status, data } = await call("rating_save", { stars: value, comment: $("rateComment").value });
    if (!ok) return msgOf($("rateMsg"), data.message || "Не вдалося надіслати", true);
    msgOf($("rateMsg"), "Дякуємо! Твій відгук надіслано.", "ok");
  });

  /* ---------- Старт ---------- */
  (async () => {
    const user = await initAuth();
    document.body.classList.toggle("guest", !user);
    if (!user) { $("matFile").disabled = true; updateQuota(); }
    loadMaterials(!!user);
    updateLevelHint();
    if (!user) $("quizCount").disabled = true;   // гостю — пробний тест на 5 питань
    try { showRating((await call("rating_get")).data); } catch (e) {}   // фідбек можна залишити й без входу
    if (user) loadHistory(); else $("histSearch").disabled = true;
    if (user) {
      $("progressHint").textContent = "Пройди перший тест, і тут з'явиться результат."; 
      loadPlan(0);   // останній план із завданнями + прогрес
    }
  })();
})();
