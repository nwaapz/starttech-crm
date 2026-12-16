const api = new URL('../api/exhibition-clients', location.href);
const storageKey = 'startech-exhibition-draft-v1';
const outboxKey = 'startech-exhibition-outbox-v1';
const eventKey = 'startech-exhibition-event-v1';
const eventsApi = new URL('../api/exhibition-events', location.href);
const questions = [
  [
    { key: 'نام و نام خانوادگی', type: 'text' },
    { key: 'شماره تلفن', type: 'tel', required: true },
    { key: 'آدرس', type: 'textarea' },
    { key: 'برندهای مجموعه', type: 'text' },
    { key: 'پیج اینستاگرام', type: 'text' },
  ],
  [
    { key: 'نوع فعالیت', choices: ['تولید کننده', 'بازرگانی', 'عمده فروش', 'خرده فروش', 'تعمیرکار'] },
    { key: 'تخصص تعمیرکار', choices: ['موتوری', 'برقی', 'جلوبندی', 'بدنه و متعلقات', 'سایر'] },
    { key: 'آیا با محصولات ما از قبل آشنایی داشته‌اید؟', choices: ['بله', 'خیر'], single: true },
  ],
  [
    { key: 'خودرو', choices: ['خودرو سواری', 'خودرو سنگین'] },
    { key: 'محصولات مورد مصرف شما', choices: ['تسمه‌ها', 'واتر پمپ', 'هرزگردها', 'قطعات برقی'] },
    { key: 'درخواست نمایندگی', choices: ['دارم', 'ندارم'], single: true },
    { key: 'درخواست خرید', choices: ['دارم', 'ندارم'], single: true },
  ],
  [
    { key: 'پیشنهادات و انتقادات', type: 'textarea' },
    { key: 'کارشناس مصاحبه', type: 'text' },
    { key: 'نتیجه نهایی', type: 'textarea' },
  ],
];

const newId = () => {
  if (crypto.randomUUID) return crypto.randomUUID();
  const bytes = crypto.getRandomValues(new Uint8Array(16));
  bytes[6] = (bytes[6] & 15) | 64;
  bytes[8] = (bytes[8] & 63) | 128;
  const hex = [...bytes].map(value => value.toString(16).padStart(2, '0')).join('');
  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
};
const fresh = () => ({ page: 0, answers: {}, requestId: newId(), clientId: null, complete: false });
let events = [];
let selectedEventId = localStorage.getItem(eventKey) || '';
let state;
try { state = { ...fresh(), ...JSON.parse(localStorage.getItem(storageKey) || '{}') }; }
catch { state = fresh(); }
state.page = Math.max(0, Math.min(questions.length - 1, Number(state.page) || 0));
let outbox;
try { outbox = JSON.parse(localStorage.getItem(outboxKey) || '[]'); }
catch { outbox = []; }
let view = 'survey';
const app = document.querySelector('#app');
const save = () => localStorage.setItem(storageKey, JSON.stringify(state));
const saveOutbox = () => localStorage.setItem(outboxKey, JSON.stringify(outbox));
const digits = value => String(value).replace(/[۰-۹٠-٩]/g, c => String('۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩'.indexOf(c) % 10)).replace(/\D/g, '');

function node(tag, className, value) {
  const el = document.createElement(tag);
  if (className) el.className = className;
  if (value !== undefined) el.textContent = value;
  return el;
}
function updateHeader() {
  const header = document.querySelector('#event-header');
  if (!header) return;
  const activeEvent = selectedEventId && events.find(event => String(event.id) === String(selectedEventId));
  header.textContent = activeEvent ? activeEvent.name : 'لطفاً از بخش تنظیمات یک رویداد انتخاب کنید';
}
function button(label, action, secondary = false) {
  const el = node('button', secondary ? 'secondary' : '', label);
  el.type = 'button';
  el.addEventListener('click', action);
  return el;
}
function message(text, kind = 'error') {
  document.querySelector('#message')?.remove();
  if (!text) return;
  const el = node('p', kind, text);
  el.id = 'message';
  document.querySelector('.card')?.append(el);
}
function queueCurrentSubmission() {
  const answers = { ...state.answers, 'شماره تلفن': digits(state.answers['شماره تلفن']) };
  if (!outbox.some(item => item.requestId === state.requestId)) {
    outbox.push({ requestId: state.requestId, answers, eventId: selectedEventId || null, queuedAt: Date.now() });
    saveOutbox();
  }
  state.queued = true;
  state.complete = true;
  save();
}
async function syncOutbox() {
  if (!navigator.onLine || !outbox.length) return;
  const pending = [...outbox];
  for (const item of pending) {
    try {
      const response = await fetch(api, {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ requestId: item.requestId, answers: item.answers, eventId: item.eventId || null }),
      });
      const body = await response.json();
      if (!response.ok || !/^\d+$/.test(String(body.clientId))) throw new Error(body.error || 'همگام‌سازی ناموفق بود');
      outbox = outbox.filter(entry => entry.requestId !== item.requestId);
      saveOutbox();
      if (state.requestId === item.requestId && !state.clientId) {
        state.clientId = String(body.clientId);
        state.queued = false;
        state.complete = false;
        save();
      }
    } catch { break; }
  }
  render();
}
async function loadEvents() {
  try {
    const response = await fetch(eventsApi);
    const body = await response.json();
    if (response.ok && Array.isArray(body.items)) {
      events = body.items;
      if (selectedEventId && !events.some(event => String(event.id) === String(selectedEventId))) selectedEventId = '';
      updateHeader();
    }
  } catch { /* offline: keep the previously selected event */ }
}
function renderSettings() {
  app.replaceChildren();
  const card = node('section', 'card');
  card.append(node('h2', '', 'تنظیمات همگام‌سازی'));
  card.append(node('p', 'hint', navigator.onLine ? 'اتصال اینترنت برقرار است.' : 'اتصال اینترنت قطع است. اطلاعات در دستگاه ذخیره می‌شود.'));
  card.append(node('p', outbox.length ? 'offline' : 'success', outbox.length ? `${outbox.length} ثبت در صف همگام‌سازی است.` : 'صف همگام‌سازی خالی است.'));
  card.append(node('h3', '', 'رویداد فعال برای ثبت‌های جدید'));
  const eventSelect = document.createElement('select'); eventSelect.className = 'field';
  eventSelect.append(new Option(events.length ? 'انتخاب رویداد' : 'رویدادی تنظیم نشده', ''));
  events.forEach(event => eventSelect.append(new Option(`${event.name}${event.location ? ` — ${event.location}` : ''}`, String(event.id))));
  eventSelect.value = selectedEventId;
  eventSelect.addEventListener('change', () => { selectedEventId = eventSelect.value; if (selectedEventId) localStorage.setItem(eventKey, selectedEventId); else localStorage.removeItem(eventKey); updateHeader(); message('رویداد فعال ذخیره شد.', 'success'); });
  card.append(eventSelect, node('p', 'hint', selectedEventId ? 'این رویداد برای مشتری‌های جدید استفاده می‌شود تا زمانی که تغییرش دهید.' : 'برای ثبت‌های جدید هنوز رویدادی انتخاب نشده است.'));
  const actions = node('div', 'actions');
  const sync = button('همگام‌سازی اکنون', async () => { sync.disabled = true; await syncOutbox(); sync.disabled = false; });
  sync.disabled = !navigator.onLine || !outbox.length;
  actions.append(sync, button('بازگشت به فرم', () => { view = 'survey'; render(); }, true));
  card.append(actions); app.append(card);
}
function answer(key, value) { state.answers[key] = value; save(); }
function renderQuestion(q) {
  const block = node('section', 'question');
  block.append(node('label', 'title', q.key));
  if (q.choices) {
    const choices = node('div', 'choices');
    const selected = Array.isArray(state.answers[q.key]) ? state.answers[q.key] : [];
    [...q.choices, ...(q.choices.includes('خیر') ? [] : ['خیر'])].forEach(value => {
      const label = node('label', 'choice');
      const input = document.createElement('input');
      input.type = q.single ? 'radio' : 'checkbox';
      input.name = q.key;
      input.checked = selected.includes(value);
      input.addEventListener('change', () => {
        const next = q.single || value === 'خیر' ? [value] :
          input.checked ? [...selected.filter(v => v !== 'خیر'), value] : selected.filter(v => v !== value);
        answer(q.key, [...new Set(next)]);
        if (!q.single) render();
      });
      label.append(input, node('span', '', value));
      choices.append(label);
    });
    block.append(choices);
  } else {
    const field = document.createElement(q.type === 'textarea' ? 'textarea' : 'input');
    field.className = 'field';
    if (q.type !== 'textarea') field.type = q.type;
    field.value = state.answers[q.key] === 'خیر' ? '' : state.answers[q.key] || '';
    field.disabled = state.answers[q.key] === 'خیر';
    field.addEventListener('input', () => answer(q.key, field.value));
    block.append(field);
    if (!q.required) {
      const label = node('label', 'choice');
      const checkbox = document.createElement('input');
      checkbox.type = 'checkbox'; checkbox.checked = state.answers[q.key] === 'خیر';
      checkbox.addEventListener('change', () => { answer(q.key, checkbox.checked ? 'خیر' : ''); render(); });
      label.append(checkbox, node('span', '', 'خیر'));
      block.append(label);
    }
  }
  return block;
}
function validate() {
  for (const q of questions[state.page]) {
    const value = state.answers[q.key];
    if (q.required) {
      if (!/^0?9\d{9}$/.test(digits(value))) return `شماره تلفن همراه را به‌درستی وارد کنید.`;
    } else if (value == null || value === '' || Array.isArray(value) && value.length === 0) {
      return `برای «${q.key}» پاسخ دهید یا «خیر» را انتخاب کنید.`;
    }
  }
  return '';
}
async function submit() {
  const problem = validate();
  if (problem) return message(problem);
  const submitButton = document.querySelector('#submit');
  submitButton.disabled = true;
  message('در حال ارسال اطلاعات…', 'hint');
  try {
    const answers = { ...state.answers, 'شماره تلفن': digits(state.answers['شماره تلفن']) };
    const response = await fetch(api, {
      method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ requestId: state.requestId, answers, eventId: selectedEventId || null }),
    });
    const body = await response.json();
    if (!response.ok || !/^\d+$/.test(String(body.clientId))) throw new Error(body.error || 'شماره مشتری دریافت نشد');
    state.clientId = String(body.clientId);
    save(); render();
  } catch (error) {
    queueCurrentSubmission();
    render();
  }
}
async function uploadCard(file) {
  if (!file || !file.type.startsWith('image/')) return message('تصویر معتبر انتخاب کنید.');
  const send = document.querySelector('#send-photo');
  send.disabled = true;
  message('در حال ارسال عکس…', 'hint');
  try {
    const image = await createImageBitmap(file);
    const scale = Math.min(1, 2000 / Math.max(image.width, image.height));
    const canvas = document.createElement('canvas');
    canvas.width = Math.round(image.width * scale);
    canvas.height = Math.round(image.height * scale);
    canvas.getContext('2d').drawImage(image, 0, 0, canvas.width, canvas.height);
    image.close();
    const jpeg = await new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', 0.85));
    if (!jpeg) throw new Error('عکس قابل پردازش نیست');
    const data = new FormData();
    data.append('photo', jpeg, 'card.jpg');
    const response = await fetch(new URL(`../api/exhibition-clients/${state.clientId}/card`, location.href), { method: 'POST', body: data });
    const body = await response.json();
    if (!response.ok) throw new Error(body.error || 'ارسال عکس ناموفق بود');
    state.complete = true; save(); render();
  } catch (error) {
    message(`عکس ارسال نشد. دوباره تلاش کنید. ${error.message}`);
    send.disabled = false;
  }
}
function render() {
  app.replaceChildren();
  updateHeader();
  const topActions = node('div', 'top-actions');
  topActions.append(button(`تنظیمات${outbox.length ? ` (${outbox.length})` : ''}`, () => { view = 'settings'; render(); }, true));
  app.append(topActions);
  if (view === 'settings') return renderSettings();
  const activeEvent = selectedEventId && events.find(event => String(event.id) === String(selectedEventId));
  const eventBanner = node('div', 'event-banner', activeEvent ? `رویداد: ${activeEvent.name}` : 'لطفاً از بخش تنظیمات یک رویداد انتخاب کنید');
  eventBanner.style.cssText = `border-radius:12px;padding:10px 14px;margin-bottom:14px;font-weight:700;background:${activeEvent ? '#e8f1ff' : '#fff4d8'};color:${activeEvent ? '#123d78' : '#855b07'};border:1px solid ${activeEvent ? '#b9d1f2' : '#f0d48a'}`;
  app.append(eventBanner);
  if (!navigator.onLine) app.append(node('p', 'offline', 'اتصال اینترنت قطع است. پاسخ‌ها روی این دستگاه ذخیره می‌شوند.'));
  const card = node('section', 'card');
  app.append(card);
  if (state.clientId) {
    card.append(node('p', 'step', 'ثبت مراجعه‌کننده'), node('div', 'number', state.clientId));
    if (state.complete) {
      card.append(node('p', 'success', 'ثبت تکمیل شد. شماره مشتری را به مسئول نمایشگاه اعلام کنید.'));
      card.append(button('مشتری جدید', () => { state = fresh(); save(); render(); }));
    } else {
      card.append(node('p', 'hint', 'از کارت ویزیت عکس بگیرید یا این مرحله را رد کنید.'));
      const label = node('label', 'camera', 'گرفتن عکس کارت ویزیت');
      const input = document.createElement('input');
      input.type = 'file'; input.accept = 'image/*'; input.setAttribute('capture', 'environment');
      input.addEventListener('change', () => { document.querySelector('#send-photo').disabled = !input.files?.length; });
      label.append(input); card.append(label);
      const actions = node('div', 'actions');
      const send = button('ارسال عکس و پایان', () => uploadCard(input.files[0]));
      send.id = 'send-photo'; send.disabled = true;
      actions.append(send, button('عبور از عکس', () => { state.complete = true; save(); render(); }, true));
      card.append(actions);
    }
    return;
  }
  if (state.queued) {
    card.append(node('p', 'step', 'ثبت محلی شد'), node('p', 'offline', 'اطلاعات روی این دستگاه ذخیره شد و پس از اتصال اینترنت برای CRM ارسال می‌شود.'));
    card.append(button('همگام‌سازی اکنون', syncOutbox, !navigator.onLine));
    card.append(button('مشتری جدید', () => { state = fresh(); save(); render(); }, true));
    return;
  }
  card.append(node('div', 'step', `صفحه ${state.page + 1} از ${questions.length}`));
  const progress = node('div', 'progress'); const fill = node('span');
  fill.style.width = `${(state.page + 1) / questions.length * 100}%`;
  progress.append(fill); card.append(progress);
  questions[state.page].forEach(q => card.append(renderQuestion(q)));
  const actions = node('div', 'actions');
  if (state.page) actions.append(button('قبلی', () => { state.page--; save(); render(); }, true));
  if (state.page < questions.length - 1) actions.append(button('بعدی', () => {
    const problem = validate(); if (problem) return message(problem);
    state.page++; save(); render(); window.scrollTo(0, 0);
  }));
  else { const send = button('ثبت اطلاعات', submit); send.id = 'submit'; actions.append(send); }
  card.append(actions);
}
window.addEventListener('online', render);
window.addEventListener('online', syncOutbox);
window.addEventListener('offline', render);
if ('serviceWorker' in navigator) navigator.serviceWorker.register('./sw.js');
loadEvents().then(() => { if (view === 'settings') render(); });
save(); render();
syncOutbox();
