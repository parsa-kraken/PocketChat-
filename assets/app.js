const app = document.getElementById('app');
let csrf = '', me = null, current = null, lastId = 0, lastEventId = 0, pollTimer = null, notificationTimer = null, unreadTimer = null, conversationTimer = null;
let conversations = [], folders = [], view = 'chats', folderFilter = 'all', lastNotificationId = 0, notificationBooted = false, registrationOpen = true, registrationIsFirstRun = false;
let activeConversationToken = 0, messageLoadInFlight = new Set(), messageReloadPending = new Set(), renderedMessageIds = new Set(), messageCache = new Map();
let sendingConversations = new Set(), pendingSendNonce = '', pendingSendSignature = '';
let notificationLoadInFlight = false, unreadRefreshInFlight = false, nativeNoticeTimes = new Map();
let searchDebounceTimer = null, searchRequestToken = 0, contactSearchToken = 0, conversationLoadToken = 0;
const peopleCache = new Map();
const memoryStorage = new Map();
const safeStorage = {
  get(key, fallback='') {
    try { const value=localStorage.getItem(key); if(value!==null){memoryStorage.set(key,value);return value;} } catch { /* local storage can be blocked by privacy settings */ }
    return memoryStorage.has(key)?memoryStorage.get(key):fallback;
  },
  set(key, value) {
    const normalized=String(value);memoryStorage.set(key,normalized);
    try { localStorage.setItem(key,normalized); } catch { /* in-memory preference remains available for this tab */ }
  }
};
const lang = () => safeStorage.get('language', 'en') === 'fa' ? 'fa' : 'en';
const dict = {
  'Chats':['Chats','گفت‌وگوها'],'Contacts':['Contacts','مخاطبین'],'Settings':['Settings','تنظیمات'],'Profile':['Profile','پروفایل'],
  'Search chats or people':['Search chats or people','جست‌وجوی گفتگو یا افراد'],'All':['All','همه'],'No conversations yet':['No conversations yet','هنوز گفت‌وگویی ندارید'],
  'Choose a conversation':['Choose a conversation','یک گفتگو را انتخاب کنید'],'Back':['Back','بازگشت'],'Send':['Send','ارسال'],'Write a message...':['Write a message...','پیام خود را بنویسید...'],
  'Account':['Account','حساب کاربری'],'Appearance':['Appearance','ظاهر برنامه'],'Light mode':['Light mode','حالت روشن'],'Dark mode':['Dark mode','حالت تیره'],
  'Language':['Language','زبان'],'English':['English','انگلیسی'],'Persian':['Persian','فارسی'],'Save changes':['Save changes','ذخیره تغییرات'],
  'Create group':['Create group','ساخت گروه'],'Create channel':['Create channel','ساخت کانال'],'Notifications':['Notifications','اعلان‌ها'],
  'Enable browser notifications':['Enable browser notifications','فعال‌سازی اعلان‌های مرورگر'],'Privacy & security':['Privacy & security','حریم خصوصی و امنیت'],
  'Blocked users':['Blocked users','کاربران مسدودشده'],'Folders':['Folders','پوشه‌ها'],'Add folder':['Add folder','افزودن پوشه'],
  'Administrator':['Administrator','مدیریت'],'Save':['Save','ذخیره'],'Cancel':['Cancel','لغو'],'Add contact':['Add contact','افزودن مخاطب'],
  'Remove contact':['Remove contact','حذف مخاطب'],'Mute':['Mute','بی‌صدا کردن'],'Unmute':['Unmute','لغو بی‌صدا'],'Block':['Block','مسدود کردن'],
  'No contacts yet':['No contacts yet','هنوز مخاطبی ندارید'],'Find people by ID, username or name':['Find people by ID, username or name','جست‌وجو با شناسه، نام کاربری یا نام'],
  'Create owner account':['Create owner account','ساخت حساب مالک'],'Waiting for administrator approval':['Waiting for administrator approval','انتظار برای تایید مدیر'],
  'Public ID':['Public ID','شناسه عمومی'],'Username':['Username','نام کاربری'],'Display name':['Display name','نام نمایشی'],'Description':['Description','توضیحات'],
  'Your profile':['Your profile','پروفایل شما'],'Change photo':['Change photo','تغییر تصویر'],'No description yet':['No description yet','توضیحاتی ثبت نشده است'],'Close':['Close','بستن'],
  'Private access':['Private access','دسترسی خصوصی'],'Public access':['Public access','دسترسی عمومی'],'Save settings':['Save settings','ذخیره تنظیمات']
};
const t = s => (dict[s] ? dict[s][lang()==='fa'?1:0] : s);
const faExtra = {
  'Welcome back':'خوش آمدید','Create an account':'ایجاد حساب کاربری','Request account':'درخواست عضویت','Sign in':'ورود',
  'Password':'رمز عبور','Verification code':'کد تأیید','6-digit authenticator code':'کد شش‌رقمی برنامه احراز هویت','Added':'افزوده‌شده',
  'Two-step verification':'تأیید دومرحله‌ای','Create your owner account':'ساخت حساب مالک','Request access to PocketChat':'درخواست دسترسی به PocketChat',
  'Already have an account? Sign in':'حساب دارید؟ وارد شوید','Please wait…':'لطفاً صبر کنید…','Verify code':'تأیید کد',
  'Username or Public ID':'نام کاربری یا شناسه عمومی','Password (12+ characters)':'رمز عبور (حداقل ۱۲ کاراکتر)',
  'Registration is currently closed by the administrator.':'ثبت‌نام در حال حاضر توسط مدیر غیرفعال شده است.',
  'Loading messages…':'در حال دریافت پیام‌ها...','No messages yet. Send the first message.':'هنوز پیامی وجود ندارد. اولین پیام را ارسال کنید.',
  'Conversation options':'گزینه‌های گفتگو','Mute notifications':'بی‌صدا کردن اعلان‌ها','Unmute notifications':'فعال‌کردن اعلان‌ها',
  'Block this user':'مسدود کردن این کاربر','Edit group / channel details':'ویرایش اطلاعات گروه یا کانال',
  'People you have added to your contact list':'افرادی که به مخاطبین اضافه کرده‌اید','Your contacts':'مخاطبین شما',
  'No results.':'نتیجه‌ای پیدا نشد.','Message':'پیام','Add':'افزودن','Remove':'حذف',
  'Manage your profile photo and personal information':'مدیریت تصویر و اطلاعات شخصی پروفایل',
  'Others can find you using this ID. Keep it unique.':'دیگران با این شناسه می‌توانند شما را پیدا کنند. شناسه باید یکتا باشد.',
  'Personalize your PocketChat experience':'شخصی‌سازی تجربه استفاده از پاکت‌چت','Theme':'قالب ظاهری',
  'Choose the interface appearance':'حالت ظاهری برنامه را انتخاب کنید','Interface language':'زبان رابط کاربری',
  'Edit profile':'ویرایش پروفایل','Sign out':'خروج از حساب','Workspace':'فضای کاری',
  'Create and manage your groups and channels from here.':'گروه‌ها و کانال‌های خود را از این بخش ایجاد و مدیریت کنید.',
  'New folder name':'نام پوشه جدید','Delete':'حذف','No folders created yet.':'هنوز پوشه‌ای ایجاد نشده است.',
  'Receive browser notifications for new messages and join requests. Notification support depends on your browser and HTTPS.':'برای پیام‌های جدید و درخواست‌های عضویت اعلان مرورگر دریافت کنید. این قابلیت به مرورگر و اتصال HTTPS وابسته است.',
  'Manage membership requests, network bans and public access.':'مدیریت درخواست‌های عضویت، مسدودسازی IP و دسترسی عمومی.',
  'Open administrator panel':'باز کردن پنل مدیریت','Conversation details':'اطلاعات گفتگو','Group / channel photo':'تصویر گروه یا کانال',
  'Name':'نام','Group name':'نام گروه','Channel name':'نام کانال',
  'Members (optional; enter public IDs or usernames separated by commas)':'اعضا (اختیاری؛ شناسه عمومی یا نام کاربری را با کاما جدا کنید)',
  'A newly created room is private to the people you add.':'گروه یا کانال تازه‌ساخته‌شده فقط برای شما و افراد افزوده‌شده قابل دسترسی است.',
  'Recent messages and account activity':'پیام‌های اخیر و فعالیت‌های حساب','Mark all read':'علامت‌گذاری همه به‌عنوان خوانده‌شده',
  'No notifications yet.':'هنوز اعلانی وجود ندارد.','Administrator panel':'پنل مدیریت',
  'Membership, network access and registration settings':'مدیریت عضویت، دسترسی شبکه و تنظیمات ثبت‌نام',
  'Registration access':'وضعیت ثبت‌نام',
  'Public access allows new users to submit registration requests. Private access closes new registration.':'در حالت عمومی کاربران جدید می‌توانند درخواست عضویت ارسال کنند. در حالت خصوصی ثبت‌نام جدید بسته می‌شود.',
  'Public registration enabled':'ثبت‌نام عمومی فعال است','Private registration enabled':'ثبت‌نام خصوصی فعال است',
  'Membership requests and users':'درخواست‌های عضویت و کاربران','IP address bans':'مسدودسازی نشانی IP',
  'IPv4 or IPv6 address':'نشانی IPv4 یا IPv6','Reason (optional)':'دلیل (اختیاری)','Ban IP':'مسدودسازی IP',
  'No IP addresses are blocked.':'هیچ نشانی IP مسدود نشده است.','Unban':'رفع مسدودیت','Approve':'تأیید','Reject':'رد',
  'Make admin':'ارتقای کاربر به مدیر','Remove admin':'حذف دسترسی مدیریت','Mark all read':'علامت‌گذاری همه به‌عنوان خوانده‌شده',
  'Search for a user by ID or open Settings to create a group or channel.':'برای شروع، فردی را با شناسه جست‌وجو کنید یا از تنظیمات گروه و کانال بسازید.',
  'No users found':'کاربری پیدا نشد','Group':'گروه','Channel':'کانال','Details':'جزئیات','Direct chat':'گفتگوی خصوصی',
  'Create group':'ساخت گروه','Create channel':'ساخت کانال','No contacts yet':'هنوز مخاطبی ندارید','Loading…':'در حال بارگذاری...',
  'People you have added to your contact list':'افرادی که به مخاطبین اضافه کرده‌اید','Your contacts':'مخاطبین شما',
  'People you have added to your contact list':'افرادی که به مخاطبین اضافه کرده‌اید','Search':'جست‌وجو',
  'Conversation updated':'اطلاعات گفتگو به‌روزرسانی شد','Contact added':'مخاطب اضافه شد','Contact removed':'مخاطب حذف شد',
  'User blocked':'کاربر مسدود شد','User unblocked':'مسدودیت کاربر برداشته شد','Folder created':'پوشه ایجاد شد',
  'Public registration enabled':'ثبت‌نام عمومی فعال است','Private registration enabled':'ثبت‌نام خصوصی فعال است',
  'Access settings updated':'تنظیمات دسترسی به‌روزرسانی شد','No blocked users.':'کاربر مسدودشده‌ای وجود ندارد.',
  'No IP addresses are blocked.':'هیچ نشانی IP مسدود نشده است.','Block account':'مسدود کردن حساب','Unblock account':'رفع مسدودیت حساب',
  'Sign out of PocketChat?':'از پاکت‌چت خارج می‌شوید؟','Notification permission:':'وضعیت مجوز اعلان:','Browser notifications enabled':'اعلان‌های مرورگر فعال شد',
  'This browser does not support notifications.':'این مرورگر از اعلان‌ها پشتیبانی نمی‌کند.',
  'New join request':'درخواست عضویت جدید','No reason':'بدون دلیل','Edit group / channel details':'ویرایش اطلاعات گروه یا کانال',
  'Create':'ایجاد','Save':'ذخیره','Cancel':'لغو','No folder':'بدون پوشه','Assign folder':'انتساب پوشه',
  'Account settings':'تنظیمات حساب','Account':'حساب کاربری','Enable browser notifications':'فعال‌سازی اعلان‌های مرورگر',
  'Privacy & security':'حریم خصوصی و امنیت','Blocked users':'کاربران مسدودشده','Your profile':'پروفایل شما',
  'Profile photo visibility':'نمایش تصویر پروفایل','Who can see your profile photo':'چه کسانی تصویر پروفایل را ببینند',
  'Last seen visibility':'نمایش آخرین بازدید','Who can see your last activity':'چه کسانی آخرین بازدید را ببینند',
  'About visibility':'نمایش توضیحات','Who can see your profile description':'چه کسانی توضیحات پروفایل را ببینند',
  'Everyone':'همه','My contacts':'مخاطبین من','Nobody':'هیچ‌کس','Visibility settings saved':'تنظیمات نمایش ذخیره شد',
  'Public ID':'شناسه عمومی','Display name':'نام نمایشی','Username':'نام کاربری','Description':'توضیحات'
};
function translateDOM(root=document) {
  if(lang()!=='fa' || !root) return;
  const walker=document.createTreeWalker(root,NodeFilter.SHOW_TEXT); let node;
  while((node=walker.nextNode())) { const raw=node.nodeValue.trim(); if(faExtra[raw]) node.nodeValue=node.nodeValue.replace(raw,faExtra[raw]); }
  root.querySelectorAll?.('[placeholder]').forEach(el=>{const p=el.getAttribute('placeholder');if(faExtra[p])el.setAttribute('placeholder',faExtra[p]);});
  root.querySelectorAll?.('[title]').forEach(el=>{const p=el.getAttribute('title');if(faExtra[p])el.setAttribute('title',faExtra[p]);});
  root.querySelectorAll?.('[aria-label]').forEach(el=>{const p=el.getAttribute('aria-label');if(faExtra[p]||dict[p])el.setAttribute('aria-label',faExtra[p]||(dict[p]&&dict[p][1])||p);});
}
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const iconPaths = {
  chats:'<path d="M21 11.5a8.4 8.4 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.4 8.4 0 0 1-3.8-.9L3 21l1.9-5.7a8.4 8.4 0 0 1-.9-3.8A8.5 8.5 0 0 1 8.7 3.9a8.4 8.4 0 0 1 3.8-.9h.5a8.5 8.5 0 0 1 8 8z"/>',
  contacts:'<path d="M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="10" cy="7" r="4"/><path d="M20 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/>',
  settings:'<circle cx="12" cy="12" r="3"/><path d="m19.4 15 .1.1 1.4 1.1-1.4 2.4-1.7-.7a8 8 0 0 1-1.7 1l-.3 1.8h-2.8l-.3-1.8a8 8 0 0 1-1.7-1l-1.7.7-1.4-2.4L7.3 15a8 8 0 0 1 0-2l-1.4-1.1 1.4-2.4 1.7.7a8 8 0 0 1 1.7-1l.3-1.8h2.8l.3 1.8a8 8 0 0 1 1.7 1l1.7-.7 1.4 2.4-1.4 1.1a8 8 0 0 1 0 2Z" transform="translate(-1 -1)"/>',
  profile:'<circle cx="12" cy="8" r="4"/><path d="M5 21a7 7 0 0 1 14 0"/>',
  search:'<circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/>',
  back:'<path d="m15 18-6-6 6-6"/>',
  more:'<circle cx="12" cy="5" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="12" cy="19" r="1"/>',
  paperclip:'<path d="m21.4 11.1-8.5 8.5a5 5 0 0 1-7.1-7.1l9.2-9.2a3.5 3.5 0 0 1 4.9 4.9l-9.2 9.2a2 2 0 0 1-2.8-2.8l8.5-8.5"/>',
  send:'<path d="m22 2-7 20-4-9-9-4Z"/><path d="M22 2 11 13"/>',
  plus:'<path d="M12 5v14M5 12h14"/>',
  check:'<path d="m5 12 4 4L19 6"/>',
  checkCheck:'<path d="m2 12 4 4L16 6"/><path d="m9 12 4 4L23 6"/>',
  bellOff:'<path d="M10.6 5.2A6 6 0 0 1 18 11v3l2 2H8"/><path d="M6.3 6.3A6 6 0 0 0 6 8v3l-2 2h12M9 19a3 3 0 0 0 6 0M3 3l18 18"/>',
  users:'<path d="M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="10" cy="7" r="4"/><path d="M20 8v6M23 11h-6"/>',
  hash:'<path d="M4 9h16M4 15h16M10 3 8 21M16 3l-2 18"/>',
  userPlus:'<path d="M15 21v-2a4 4 0 0 0-4-4H7a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M19 8v6M22 11h-6"/>',
  userMinus:'<path d="M15 21v-2a4 4 0 0 0-4-4H7a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M17 11h6"/>',
  sun:'<circle cx="12" cy="12" r="4"/><path d="M12 2v2m0 16v2M4.93 4.93l1.42 1.42m11.3 11.3 1.42 1.42M2 12h2m16 0h2M4.93 19.07l1.42-1.42m11.3-11.3 1.42-1.42"/>',
  moon:'<path d="M20.9 13A9 9 0 0 1 11 3.1 9 9 0 1 0 20.9 13Z"/>',
  globe:'<circle cx="12" cy="12" r="10"/><path d="M2 12h20M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10Z"/>',
  folder:'<path d="M3 7a2 2 0 0 1 2-2h5l2 2h7a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2Z"/>',
  camera:'<path d="M14 4h-4l-2 3H5a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2h-3Z"/><circle cx="12" cy="13" r="3"/>',
  logout:'<path d="M10 17l5-5-5-5M15 12H3"/><path d="M12 3h7a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-7"/>',
  download:'<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="m7 10 5 5 5-5M12 15V3"/>',
  trash:'<path d="M3 6h18M8 6V4h8v2m3 0-1 14H6L5 6m4 4v6m6-6v6"/>',
  shield:'<path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11Z"/><path d="m9 12 2 2 4-4"/>',
  info:'<circle cx="12" cy="12" r="10"/><path d="M12 16v-4m0-4h.01"/>',
  bell:'<path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4"/>',
  image:'<rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="m21 15-5-5L5 21"/>',
  lock:'<rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/>',
  pencil:'<path d="m16 4 4 4L8 20H4v-4Z"/><path d="m14 6 4 4"/>',
  wifiOff:'<path d="M3 3l18 18M8.5 8.5a5 5 0 0 1 7 0M5 12a10 10 0 0 1 2-1.8M2 8a15 15 0 0 1 4-2.5M22 8a15 15 0 0 0-4-2.5M12 20h.01"/>',
  checkCircle:'<circle cx="12" cy="12" r="10"/><path d="m8 12 3 3 5-6"/>',
  close:'<path d="m18 6-12 12M6 6l12 12"/>',
  file:'<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/><path d="M14 2v6h6"/>'
};
function icon(name,size=18,extraClass='') {
  const paths=iconPaths[name]||iconPaths.info;
  return `<svg class="ui-icon ${extraClass}" width="${size}" height="${size}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">${paths}</svg>`;
}

const initials = s => String(s || '?').trim().split(/\s+/).slice(0,2).map(x=>x[0]||'').join('').toUpperCase() || '?';
const imageUrl = (userId, conversationId) => userId ? `api.php?action=avatar&user_id=${encodeURIComponent(userId)}` : `api.php?action=avatar&conversation_id=${encodeURIComponent(conversationId)}`;
function avatar(user, kind='user') {
  if (!user) return `<span class="avatar">?</span>`;
  const id = kind === 'room' ? user.id : user.id;
  const src = user.avatar ? imageUrl(kind === 'room' ? 0 : id, kind === 'room' ? id : 0) : '';
  return `<span class="avatar ${kind==='room'?'room-avatar':''}">${src ? `<img src="${src}" alt="" onerror="this.remove()">` : esc(initials(user.display_name || user.title || user.display_title))}</span>`;
}
async function api(action, opts={}) {
  const headers = {...(opts.headers || {})};
  if (opts.body) headers['X-CSRF-Token'] = csrf;
  let res;
  try {
    res = await fetch('api.php?action=' + encodeURIComponent(action) + (opts.query || ''), {
      credentials: 'same-origin', cache: 'no-store', ...opts, headers
    });
  } catch (cause) {
    const error = new Error(lang()==='fa' ? 'ارتباط با سرور برقرار نشد. اتصال اینترنت و آدرس سایت را بررسی کنید.' : 'Could not reach the server. Check your connection and site address.');
    error.code = 'NETWORK_ERROR'; error.cause = cause; throw error;
  }
  let data;
  try { data = await res.json(); }
  catch {
    const error = new Error(lang()==='fa' ? 'پاسخ سرور قابل خواندن نیست. وضعیت PHP و خطاهای هاست را بررسی کنید.' : 'The server returned an unreadable response. Check PHP and hosting errors.');
    error.code = 'INVALID_RESPONSE'; error.status = res.status; throw error;
  }
  if (!res.ok) {
    const message = lang()==='fa' ? (data.message_fa || data.error) : data.error;
    const error = new Error(message || (lang()==='fa' ? 'درخواست انجام نشد.' : 'Request failed.'));
    error.code = data.code || 'HTTP_ERROR'; error.status = res.status; error.details = data; throw error;
  }
  return data;
}
function theme() {
  const selected = safeStorage.get('theme', 'light') === 'dark' ? 'dark' : 'light';
  document.documentElement.dataset.theme = selected;
  document.documentElement.lang = lang();
  document.documentElement.dir = lang()==='fa' ? 'rtl' : 'ltr';
}
function setTheme(value) { safeStorage.set('theme', value === 'dark' ? 'dark' : 'light'); theme(); if(view==='settings') renderSettings(); }
function setLanguage(value) {
  safeStorage.set('language',value === 'fa' ? 'fa' : 'en');theme();
  const labels={chats:'Chats',contacts:'Contacts',settings:'Settings',profile:'Profile'};
  document.querySelectorAll('.mobile-nav [data-view],.side-actions [data-view]').forEach(button=>{const label=button.querySelector('span:not(.unread-pill)');if(label&&labels[button.dataset.view])label.textContent=t(labels[button.dataset.view]);});
  const search=document.getElementById('search');if(search){search.placeholder=t('Search chats or people');search.setAttribute('aria-label',t('Search chats or people'));}
  renderFolderTabs();renderConversationList();renderCurrentView();setActiveNav();
}
function notice(message, type='info') {
  const old = document.querySelector('.toast'); if (old) old.remove();
  const el = document.createElement('div'); el.className = `toast ${type}`; el.textContent = message; document.body.appendChild(el);
  setTimeout(()=>el.remove(), 3600);
}
function authView(register=false,twoFactor=false) {
  register = !twoFactor && registrationOpen && register;
  const passwordMinLength = register ? 'minlength="12"' : '';
  const passwordPlaceholder = register ? t('Password (12+ characters)') : t('Password');
  const passwordAutocomplete = register ? 'new-password' : 'current-password';
  const fields = twoFactor
    ? '<label class="auth-label" for="auth-code">Verification code</label><input id="auth-code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9A-Za-z-]{6,20}" maxlength="20" placeholder="6-digit authenticator code" aria-label="6-digit authenticator code" required>'
    : `${register?'<label class="auth-label" for="auth-display-name">Display name</label><input id="auth-display-name" name="display_name" placeholder="Display name" maxlength="60" autocomplete="name" aria-label="Display name" required>':''}<label class="auth-label" for="auth-username">Username or Public ID</label><input id="auth-username" name="username" placeholder="Username or Public ID" autocomplete="username" autocapitalize="none" spellcheck="false" aria-label="Username or Public ID" required><label class="auth-label" for="auth-password">${passwordPlaceholder}</label><input id="auth-password" name="password" type="password" ${passwordMinLength} maxlength="200" placeholder="${passwordPlaceholder}" autocomplete="${passwordAutocomplete}" aria-label="${passwordPlaceholder}" required>`;
  const submitLabel = twoFactor ? 'Verify code' : register ? (registrationIsFirstRun ? t('Create owner account') : 'Request account') : 'Sign in';
  const securePage = window.location.protocol === 'https:' || ['localhost','127.0.0.1','[::1]'].includes(window.location.hostname);
  app.innerHTML = `<section class="auth" aria-labelledby="auth-title"><div class="auth-brand"><img class="auth-logo" src="assets/logo.webp" alt=""><div><h1 id="auth-title">PocketChat</h1><p class="auth-subtitle">${twoFactor?'Two-step verification':register?(registrationIsFirstRun?'Create your owner account':'Request access to PocketChat'):'Welcome back'}</p></div></div><div id="notice" role="status" aria-live="polite" aria-atomic="true"></div>${!securePage?'<p class="security-warning" role="alert">برای ورود امن، سایت باید با HTTPS باز شود. گواهی SSL را در DirectAdmin فعال کنید و سپس صفحه را دوباره باز کنید.</p>':''}<form id="authform" autocomplete="on">${fields}<button class="primary" type="submit">${submitLabel}</button></form>${!twoFactor&&registrationOpen?`<button class="link" id="switch" type="button">${register?'Already have an account? Sign in':'Create an account'}</button>`:''}</section>`;
  translateDOM(app);
  const switchButton=document.getElementById('switch'); if(switchButton)switchButton.onclick=()=>authView(!register);
  const form=document.getElementById('authform');
  form.onsubmit=async e=>{
    e.preventDefault();
    if(!form.reportValidity())return;
    const submit=form.querySelector('button[type="submit"]');
    if(submit){submit.disabled=true;submit.setAttribute('aria-busy','true');submit.dataset.originalText=submit.textContent;submit.textContent=lang()==='fa'?'در حال بررسی…':'Please wait…';}
    const d=Object.fromEntries(new FormData(form));
    const authNotice=document.getElementById('notice');
    try{
      const action=twoFactor?'login_2fa':register?'register':'login';
      const a=await api(action,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(d)});
      if(twoFactor){setTimeout(start,150);return;}
      if(a.owner_created){await start();return;}
      if(a.requires_2fa){if(a.csrf)csrf=a.csrf;authView(false,true);return;}
      if(register){authNotice.className='auth-notice info';authNotice.textContent=lang()==='fa'?(a.message_fa||a.message):a.message;return;}
      authNotice.className='auth-notice success';authNotice.textContent=a.message||'Signed in';setTimeout(start,150);
    }catch(x){
      const pending=x.code==='PENDING_APPROVAL'||x.message==='انتظار برای تایید مدیر';
      authNotice.className='auth-notice '+(pending?'pending':'error');
      authNotice.textContent=pending?'انتظار برای تایید مدیر':(x.code==='HTTPS_REQUIRED'&&lang()==='fa'?(x.details?.message_fa||'برای ورود، ابتدا HTTPS را فعال کنید.'):x.message);
    }finally{
      if(submit){submit.disabled=false;submit.removeAttribute('aria-busy');submit.textContent=submit.dataset.originalText||submitLabel;delete submit.dataset.originalText;}
    }
  };
}

function shell() {
  app.innerHTML = `<div class="shell" id="shell">
    <aside class="sidebar">
      <div class="brand"><div class="brand-name"><img class="brand-logo" src="assets/logo.webp" alt="PocketChat"><h2>PocketChat</h2></div></div>
      <input class="search" id="search" type="search" aria-label="${t('Search chats or people')}" placeholder="${t('Search chats or people')}" autocomplete="off">
      <div class="folder-tabs" id="folder-tabs"><button class="folder-tab active" data-folder="all">${t('All')}</button></div>
      <div class="list" id="list"></div>
      <div class="side-actions"><button data-view="contacts">${icon('contacts',18)}<span>${t('Contacts')}</span></button><button data-view="settings">${icon('settings',18)}<span>${t('Settings')}</span><span class="unread-pill settings-pending-badge hidden">0</span></button><button data-view="profile">${icon('profile',18)}<span>${t('Profile')}</span><span class="unread-pill profile-unread-badge hidden">0</span></button></div>
    </aside>
    <main class="chat" id="main-panel"><section class="welcome"><img src="assets/logo.webp" alt=""><h2>PocketChat</h2><p>${t('Choose a conversation')}</p></section></main>
    <nav class="mobile-nav" aria-label="Primary navigation"><button class="active" data-view="chats"><b>${icon('chats',20)}</b><span>${t('Chats')}</span></button><button data-view="contacts"><b>${icon('contacts',20)}</b><span>${t('Contacts')}</span></button><button data-view="settings"><b>${icon('settings',20)}</b><span>${t('Settings')}</span><span class="unread-pill settings-pending-badge hidden">0</span></button><button data-view="profile"><b>${icon('profile',20)}</b><span>${t('Profile')}</span><span class="unread-pill profile-unread-badge hidden">0</span></button></nav>
    <div id="modal-root"></div>
  </div>`;
  translateDOM(app);
  document.getElementById('search').addEventListener('input', e=>{
    const value=e.target.value;
    clearTimeout(searchDebounceTimer);
    searchRequestToken++;conversationLoadToken++;
    if(!value.trim()){loadConversations();return;}
    searchDebounceTimer=setTimeout(()=>searchUsers(value),240);
  });
  document.querySelectorAll('[data-view]').forEach(b=>b.onclick=()=>navigate(b.dataset.view));
  loadFolders().then(()=>loadConversations());
  loadNotifications(true);
  refreshUnreadBadge();
  if(notificationTimer)clearInterval(notificationTimer); notificationTimer=setInterval(()=>{if(document.visibilityState==='visible')loadNotifications(false)},15000);
  if(unreadTimer)clearInterval(unreadTimer); unreadTimer=setInterval(()=>{if(document.visibilityState==='visible')refreshUnreadBadge()},15000);
  if(!window.__pocketChatVisibilityBound){window.__pocketChatVisibilityBound=true;document.addEventListener('visibilitychange',()=>{if(document.visibilityState==='visible'){if(current)loadMessages();loadNotifications(false);refreshUnreadBadge();}})}
  if(conversationTimer)clearInterval(conversationTimer); conversationTimer=setInterval(()=>{const search=document.getElementById('search');if(view==='chats'&&!current&&(!search||!search.value.trim()))loadConversations()},12000);
}
function updateUnreadBadge(value) {
  const count = Math.max(0, Number(value)||0);
  document.querySelectorAll('.profile-unread-badge').forEach(b=>{b.textContent=count>99?'99+':String(count);b.classList.toggle('hidden',count===0);});
}
function updatePendingRequestsBadge(value) {
  const count = Math.max(0, Number(value)||0);
  document.querySelectorAll('.settings-pending-badge').forEach(b=>{b.textContent=count>99?'99+':String(count);b.classList.toggle('hidden',count===0);});
}
async function refreshUnreadBadge() {
  if(!me||unreadRefreshInFlight)return;
  unreadRefreshInFlight=true;
  try { const d=await api('unread_count'); updateUnreadBadge(d.unread_count); updatePendingRequestsBadge(d.pending_requests); } catch(e) { /* keep the last known count */ }
  finally { unreadRefreshInFlight=false; }
}
function setActiveNav() {
  document.querySelectorAll('.mobile-nav [data-view],.side-actions [data-view]').forEach(b=>{
    const active=b.dataset.view===view;
    b.classList.toggle('active',active);
    if(active)b.setAttribute('aria-current','page');else b.removeAttribute('aria-current');
  });
}
function navigate(next) {
  view=next; current=null; activeConversationToken++; if(pollTimer)clearInterval(pollTimer);
  const shell=document.getElementById('shell'); shell.classList.remove('in-chat'); shell.classList.toggle('page-open',next!=='chats');
  setActiveNav();
  if(next==='chats') { document.getElementById('main-panel').innerHTML=`<section class="welcome"><img src="assets/logo.webp" alt=""><h2>PocketChat</h2><p>${t('Choose a conversation')}</p></section>`; loadConversations(); }
  else renderCurrentView();
}
function renderCurrentView() {
  theme();
  if(view==='settings')renderSettings(); else if(view==='contacts')renderContacts(); else if(view==='profile')renderProfile(); else if(view==='admin')renderAdmin();
}
async function loadFolders() {
  try { const d=await api('folders'); folders=d.folders; renderFolderTabs(); } catch(e) { folders=[]; }
}
function renderFolderTabs() {
  const root=document.getElementById('folder-tabs'); if(!root)return;
  root.innerHTML=`<button class="folder-tab ${folderFilter==='all'?'active':''}" data-folder="all">${t('All')}</button>`+folders.map(f=>`<button class="folder-tab ${String(folderFilter)===String(f.id)?'active':''}" data-folder="${f.id}">${esc(f.name)}</button>`).join('');
  root.querySelectorAll('[data-folder]').forEach(b=>b.onclick=()=>{folderFilter=b.dataset.folder;renderFolderTabs();renderConversationList();});
}
async function loadConversations() {
  const token=++conversationLoadToken;
  try {
    const d=await api('conversations');
    if(token!==conversationLoadToken || document.getElementById('search')?.value.trim())return;
    conversations=d.conversations;renderConversationList();updateUnreadBadge(conversations.reduce((sum,c)=>sum+Number(c.unread_count||0),0));
  } catch(e) { if(token===conversationLoadToken)notice(e.message,'error'); }
}
function renderConversationList() {
  const list=document.getElementById('list'); if(!list)return;
  const rows=conversations.filter(c=>folderFilter==='all'||String(c.folder_id)===String(folderFilter));
  list.innerHTML=rows.map(c=>{
    const isDirect=c.type==='direct';
    const av=isDirect ? (c.peer_avatar?`<span class="avatar"><img src="${imageUrl(c.peer_id)}" alt="" onerror="this.remove()"></span>`:`<span class="avatar">${esc(initials(c.display_title))}</span>`) : (c.avatar?`<span class="avatar room-avatar"><img src="${imageUrl(0,c.id)}" alt="" onerror="this.remove()"></span>`:`<span class="avatar room-avatar">${icon(c.type==='channel'?'hash':'users',20)}</span>`);
    const foldersOption=`<select class="folder-select" aria-label="Assign folder"><option value="0">No folder</option>${folders.map(f=>`<option value="${f.id}" ${String(c.folder_id)===String(f.id)?'selected':''}>${esc(f.name)}</option>`).join('')}</select>`;
    const unread=Number(c.unread_count||0);
    return `<div class="conversation-row"><button class="item ${current&&current.id==c.id?'selected':''} ${unread?'has-unread':''}" data-id="${c.id}">${av}<span class="item-copy"><strong>${esc(c.display_title||'Untitled')}</strong><small>${esc(c.last_message||c.description||c.type)} ${Number(c.is_muted)?' · muted':''}</small></span>${unread?`<span class="chat-unread-pill">${unread>99?'99+':unread}</span>`:''}${Number(c.is_muted)?`<span class="muted-mark" title="Muted">${icon('bellOff',15)}</span>`:''}</button>${folders.length?foldersOption:''}</div>`;
  }).join('') || `<div class="empty">${t('No conversations yet')}<br><small>Search for a user by ID or open Settings to create a group or channel.</small></div>`;
  translateDOM(list);
  list.querySelectorAll('[data-id]').forEach(b=>b.onclick=()=>openConversation(conversations.find(c=>String(c.id)===b.dataset.id)));
  list.querySelectorAll('.folder-select').forEach((s,i)=>{s.onchange=async e=>{e.stopPropagation();const row=s.closest('.conversation-row');const id=Number(row.querySelector('[data-id]').dataset.id);try{await api('folder_assign',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({conversation_id:id,folder_id:Number(s.value)})});await loadConversations();}catch(x){notice(x.message,'error')}}});
}
async function searchUsers(term) {
  const token=++searchRequestToken;
  conversationLoadToken++;
  const query=String(term||'').trim();
  if(!query){loadConversations();return;}
  try {
    const d=await api('users',{query:'&q='+encodeURIComponent(query)});
    if(token!==searchRequestToken || document.getElementById('search')?.value.trim()!==query)return;
    const list=document.getElementById('list');
    list.innerHTML=d.users.map(u=>`<button class="item" data-user="${u.id}">${u.avatar?`<span class="avatar"><img src="${imageUrl(u.id)}" alt="" onerror="this.remove()"></span>`:`<span class="avatar">${esc(initials(u.display_name))}</span>`}<span class="item-copy"><strong>${esc(u.display_name)}</strong><small>@${esc(u.username)} · ${esc(u.public_id)} · Account #${Number(u.id)}</small></span>${Number(u.is_contact)?`<span class="contact-check" title="Contact">${icon('checkCircle',17)}</span>`:''}</button>`).join('')||'<div class="empty">No users found</div>';
    translateDOM(list);
    list.querySelectorAll('[data-user]').forEach(b=>b.onclick=()=>startDirect(d.users.find(u=>String(u.id)===b.dataset.user)));
  } catch(e) { if(token===searchRequestToken)notice(e.message,'error'); }
}
async function startDirect(user) {
  try {
    const searchInput=document.getElementById('search');if(searchInput)searchInput.value='';searchRequestToken++;conversationLoadToken++;clearTimeout(searchDebounceTimer);
    const d=await api('create_conversation',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({type:'direct',user_ids:[user.id]})});
    await loadConversations(); const c=conversations.find(x=>Number(x.id)===Number(d.conversation_id)); if(c)openConversation(c); else notice('Conversation was created. Refresh the chat list.');
  } catch(e) { notice(e.message,'error'); }
}
function openConversation(c) {
  if(!c)return;
  activeConversationToken++;
  const token=activeConversationToken;
  current=c; view='chats'; lastId=0; lastEventId=0; renderedMessageIds=new Set(); messageCache=new Map(); pendingSendNonce=''; pendingSendSignature='';
  const shell=document.getElementById('shell'); shell.classList.add('in-chat'); shell.classList.remove('page-open'); setActiveNav();
  const isDirect=c.type==='direct';
  const peerId=Number(c.peer_id||0);
  const av=isDirect?(c.peer_avatar?`<span class="avatar"><img src="${imageUrl(peerId)}" alt="" onerror="this.remove()"></span>`:`<span class="avatar">${esc(initials(c.display_title))}</span>`):(c.avatar?`<span class="avatar room-avatar"><img src="${imageUrl(0,c.id)}" alt="" onerror="this.remove()"></span>`:`<span class="avatar room-avatar">${icon(c.type==='channel'?'hash':'users',20)}</span>`);
  const contactLabel=Number(c.is_contact)?t('Remove contact'):t('Add contact');
  document.getElementById('main-panel').innerHTML=`<header class="chathead"><div class="chat-title-wrap"><button class="iconbtn back-btn" id="back" aria-label="Back">${icon('back',19,'directional-icon')}</button>${av}<div class="chat-title"><b>${esc(c.display_title||'Conversation')}</b><small>${isDirect?('@'+esc(c.peer_username||'')):(c.type==='channel'?'Channel':'Group')}</small></div></div><div class="chat-actions">${isDirect?`<button class="soft" id="contact-action">${contactLabel}</button>`:`<button class="soft" id="room-edit">Details</button>`}<button class="iconbtn" id="more-actions" title="More options" aria-label="More options">${icon('more',19)}</button></div></header><div class="connection-banner hidden" id="connection-banner">${icon('wifiOff',16)}<span>Connection interrupted. Reconnecting…</span></div><div class="chatbody" id="messages" role="log" aria-live="polite" aria-relevant="additions text" aria-label="Conversation messages"><div class="empty">Loading messages…</div></div><form class="composer" id="sendform"><label class="iconbtn attach-btn" title="Attach file" aria-label="Attach file">${icon('paperclip',18)}<input type="file" id="file" aria-label="Attach file" hidden accept="image/*,video/mp4,video/webm,.pdf,.txt"></label><span class="selected-file hidden" id="selected-file"></span><input type="text" id="message" aria-label="${t('Write a message...')}" placeholder="${t('Write a message...')}" autocomplete="off" maxlength="10000"><button class="primary send-button" type="submit" id="send-button">${icon('send',17)}<span>${t('Send')}</span></button></form>`;
  translateDOM(document.getElementById('main-panel'));
  document.getElementById('back').onclick=()=>{shell.classList.remove('in-chat');current=null;activeConversationToken++;if(pollTimer)clearInterval(pollTimer);loadConversations();refreshUnreadBadge()};
  document.getElementById('sendform').onsubmit=sendMessage;
  document.getElementById('file').onchange=e=>{const input=e.target,f=input.files?.[0],label=document.getElementById('selected-file');if(f&&f.size>25*1024*1024){notice('The selected file exceeds the 25 MB limit.','error');input.value='';if(label){label.textContent='';label.classList.add('hidden')}return;}if(label){label.textContent=f?f.name:'';label.classList.toggle('hidden',!f);}};
  document.getElementById('more-actions').onclick=openChatMenu;
  document.getElementById('messages').onclick=e=>{const b=e.target.closest('[data-message-menu]');if(b)openMessageMenu(Number(b.dataset.messageMenu));};
  if(isDirect) document.getElementById('contact-action').onclick=()=>toggleContact(peerId,Number(current?.is_contact ?? c.is_contact));
  else document.getElementById('room-edit').onclick=editConversation;
  loadMessages(true).then(()=>{if(current&&Number(current.id)===Number(c.id))loadConversations()});
  if(pollTimer)clearInterval(pollTimer); pollTimer=setInterval(()=>{if(document.visibilityState==='visible')loadMessages()},5000);
}
async function loadMessages(force=false) {
  if(!current)return;
  const conversationId=Number(current.id), token=activeConversationToken;
  if(messageLoadInFlight.has(conversationId)){if(force)messageReloadPending.add(conversationId);return;}
  messageLoadInFlight.add(conversationId);
  const after=lastId;
  try {
    const d=await api('messages',{query:'&conversation_id='+conversationId+'&after='+after+'&event_after='+lastEventId+'&mark_read='+(document.visibilityState==='visible'?'1':'0')});
    if(!current||Number(current.id)!==conversationId||token!==activeConversationToken)return;
    const box=document.getElementById('messages'); if(!box)return;
    const wasNearBottom=after===0 || (box.scrollHeight-box.scrollTop-box.clientHeight)<140;
    document.getElementById('connection-banner')?.classList.add('hidden');
    if(after===0)box.innerHTML='';
    if(after===0)lastEventId=Number(d.event_cursor||0);
    let appended=false;
    for(const m of d.messages){
      const messageId=Number(m.id);
      if(renderedMessageIds.has(messageId))continue;
      renderedMessageIds.add(messageId);
      lastId=Math.max(lastId,messageId);
      messageCache.set(messageId,m);
      const own=Number(m.sender_id)===Number(me.id);
      const av=m.avatar?`<img class="message-avatar" src="${imageUrl(m.sender_id)}" alt="" onerror="this.remove()">`:`<span class="message-avatar fallback">${esc(initials(m.display_name))}</span>`;
      box.appendChild(renderMessageElement(m)); appended=true;
    }
    for(const event of (d.events||[])){
      lastEventId=Math.max(lastEventId,Number(event.id||0));
      const existing=document.querySelector(`[data-message-id="${Number(event.message_id)}"]`);
      if(event.type==='expire'){existing?.remove();continue;}
      if(event.message){
        const updated=event.message;
        if(existing){
          messageCache.set(Number(updated.id),updated);
          const textNode=existing.querySelector('.message-text');
          if(textNode)textNode.textContent=updated.is_deleted?'This message was deleted':updated.body;
          const attachment=existing.querySelector('.attachment');if(updated.is_deleted&&attachment)attachment.remove();
          const edited=existing.querySelector('.edited-mark');if(updated.edited_at&&!edited){const mark=document.createElement('small');mark.className='edited-mark';mark.textContent='edited';textNode?.after(mark);}
        }else if(Number(updated.sender_id)===Number(me.id)&&after===0){/* history page already contains this item */}
      }
    }
    for(const receipt of (d.receipts||[])){
      const badge=document.querySelector(`[data-receipt-for="${Number(receipt.message_id)}"]`);
      if(badge){const recipients=Number(receipt.recipient_count||0);const read=recipients>0&&Number(receipt.read_count)>=recipients;const delivered=recipients>0&&Number(receipt.delivered_count)>=recipients;badge.innerHTML=icon(read?'checkCheck':'check',14);badge.title=read?'Read':delivered?'Delivered':'Sent';}
    }
    if(!box.children.length)box.innerHTML='<div class="empty">No messages yet. Send the first message.</div>';
    if(appended&&wasNearBottom)box.scrollTop=box.scrollHeight;
    // The messages endpoint marks this open conversation read on the server.
    refreshUnreadBadge();
  } catch(e) {
    const banner=document.getElementById('connection-banner');
    if(banner && (e.code==='NETWORK_ERROR'||e.code==='INVALID_RESPONSE'||/network|fetch|connection/i.test(e.message))){
      const label=banner.querySelector('span');if(label)label.textContent=lang()==='fa'?'ارتباط قطع شده است؛ تلاش دوباره انجام می‌شود…':'Connection interrupted. Retrying…';
      banner.classList.remove('hidden');
    } else if(e.status===401){notice(lang()==='fa'?'نشست شما منقضی شده است؛ دوباره وارد شوید.':'Your session expired. Please sign in again.','error');setTimeout(()=>location.reload(),900);}
    else if(e.status>=400){notice(e.message,'error');}
  }
  finally {
    messageLoadInFlight.delete(conversationId);
    if(messageReloadPending.has(conversationId)){
      messageReloadPending.delete(conversationId);
      if(current&&Number(current.id)===conversationId)Promise.resolve().then(()=>loadMessages());
    }
  }
}
function renderMessageElement(m) {
  const own=Number(m.sender_id)===Number(me.id);
  const av=m.avatar?`<img class="message-avatar" src="${imageUrl(m.sender_id)}" alt="" onerror="this.remove()">`:`<span class="message-avatar fallback">${esc(initials(m.display_name))}</span>`;
  const deleted=Number(m.is_deleted)===1;
  const attach=!deleted&&m.attachment_name?`<p class="attachment"><a href="api.php?action=download&id=${Number(m.id)}">${esc(m.attachment_name)}</a></p>`:'';
  const status=own?`<span class="message-receipt" data-receipt-for="${Number(m.id)}" title="Sent">${icon('check',14)}</span>`:'';
  const actions=`<button type="button" class="message-more" data-message-menu="${Number(m.id)}" aria-label="Message options">${icon('more',16)}</button>`;
  const el=document.createElement('div');el.className='message-line '+(own?'own':'');el.dataset.messageId=String(m.id);el.dataset.senderId=String(m.sender_id);
  el.innerHTML=`${own?'':av}<div class="msg ${own?'mine':''}">${own?'':`<b class="sender-name">${esc(m.display_name)}</b>`}<div class="message-text">${esc(deleted?'This message was deleted':m.body).replace(/\n/g,'<br>')}</div>${deleted?'':attach}${m.edited_at&&!deleted?'<small class="edited-mark">edited</small>':''}<div class="message-meta"><small>${esc(m.created_at)}</small>${status}${actions}</div></div>`;
  return el;
}
function openMessageMenu(messageId) {
  const message=messageCache.get(messageId);if(!message||!current)return;
  const own=Number(message.sender_id)===Number(me.id);
  openModal(`<h2>Message options</h2><div class="menu-options">${own&&!Number(message.is_deleted)?'<button class="soft" id="edit-message">Edit message</button><button class="soft danger-action" id="delete-message">Delete message</button>':''}${!own?'<button class="soft danger-action" id="report-message">Report message / user</button>':''}</div><div class="modal-actions"><button class="soft" id="message-close">${t('Close')}</button></div>`,root=>{
    root.querySelector('#message-close').onclick=closeModal;
    const edit=root.querySelector('#edit-message');if(edit)edit.onclick=()=>{
      closeModal();openModal(`<h2>Edit message</h2><form id="edit-message-form"><textarea class="field" name="body" rows="4" maxlength="10000" required>${esc(message.body)}</textarea><div class="modal-actions"><button type="button" class="soft" id="cancel-edit">${t('Cancel')}</button><button class="primary">Save</button></div></form>`,r=>{
        r.querySelector('#cancel-edit').onclick=closeModal;r.querySelector('#edit-message-form').onsubmit=async e=>{e.preventDefault();const body=new FormData(e.target).get('body');try{await api('message_edit',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({message_id:messageId,body})});closeModal();await loadMessages();notice('Message edited','success')}catch(x){notice(x.message,'error')}};
      });
    };
    const del=root.querySelector('#delete-message');if(del)del.onclick=async()=>{if(!confirm('Delete this message for everyone in the conversation?'))return;try{await api('message_delete',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({message_id:messageId})});closeModal();await loadMessages();notice('Message deleted','success')}catch(x){notice(x.message,'error')}};
    const report=root.querySelector('#report-message');if(report){report.onclick=()=>{closeModal();openReportDialog(Number(message.sender_id),messageId)};}
  });
}
function openReportDialog(targetUserId=0,messageId=0) {
  openModal(`<h2>Report content</h2><form id="report-form"><label>Reason</label><select class="field" name="reason"><option value="spam">Spam</option><option value="harassment">Harassment</option><option value="impersonation">Impersonation</option><option value="illegal_content">Illegal content</option><option value="other">Other</option></select><label>Additional details</label><textarea class="field" name="details" maxlength="1000" rows="3"></textarea><div class="modal-actions"><button type="button" class="soft" id="cancel-report">${t('Cancel')}</button><button class="primary">Submit report</button></div></form>`,root=>{
    root.querySelector('#cancel-report').onclick=closeModal;root.querySelector('#report-form').onsubmit=async e=>{e.preventDefault();const d=Object.fromEntries(new FormData(e.target));d.target_user_id=targetUserId;d.message_id=messageId;try{await api('report_create',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(d)});closeModal();notice('Report submitted','success')}catch(x){notice(x.message,'error')}};
  });
}

async function sendMessage(e) {
  e.preventDefault();
  if(!current)return;
  const conversationId=Number(current.id);
  if(sendingConversations.has(conversationId))return;
  const input=document.getElementById('message'), fileInput=document.getElementById('file');
  const text=input.value.trim(), file=fileInput.files[0];
  if(!text&&!file)return;
  const signature=[conversationId,text,file?`${file.name}:${file.size}:${file.lastModified}`:''].join('|');
  if(signature!==pendingSendSignature){
    pendingSendSignature=signature;
    pendingSendNonce=(window.crypto&&crypto.randomUUID)?crypto.randomUUID():(Date.now().toString(36)+'-'+Math.random().toString(36).slice(2)+'-'+Math.random().toString(36).slice(2));
  }
  const sendButton=document.getElementById('send-button');
  const form=new FormData(); form.append('conversation_id',conversationId); form.append('message',text); form.append('client_nonce',pendingSendNonce); if(file)form.append('file',file);
  sendingConversations.add(conversationId); if(sendButton){sendButton.disabled=true;const label=sendButton.querySelector('span');if(label)label.textContent=lang()==='fa'?'در حال ارسال…':'Sending…';}
  try {
    await api('send',{method:'POST',body:form});
    if(!current||Number(current.id)!==conversationId)return;
    input.value=''; fileInput.value=''; const selectedFile=document.getElementById('selected-file');if(selectedFile){selectedFile.textContent='';selectedFile.classList.add('hidden');} pendingSendNonce=''; pendingSendSignature='';
    await loadMessages(true); await loadConversations(); refreshUnreadBadge();
  } catch(x){notice(x.message,'error');}
  finally {
    sendingConversations.delete(conversationId);
    if(sendButton&&document.getElementById('send-button')===sendButton){sendButton.disabled=false;const label=sendButton.querySelector('span');if(label)label.textContent=t('Send');}
  }
}
function openChatMenu() {
  const c=current;if(!c)return;const direct=c.type==='direct';
  openModal(`<h2>Conversation options</h2><div class="menu-options">${!direct?'<button class="soft" id="menu-details">Edit group / channel details</button>':''}<button class="soft" id="menu-mute">${Number(c.is_muted)?'Unmute notifications':'Mute notifications'}</button><button class="soft" id="menu-disappearing">Disappearing messages</button>${direct?'<button class="soft danger-action" id="menu-report">Report user</button><button class="soft danger-action" id="menu-block">Block this user</button>':''}</div><div class="modal-actions"><button class="soft" id="menu-close">${t('Close')}</button></div>`,root=>{
    root.querySelector('#menu-close').onclick=closeModal;
    root.querySelector('#menu-mute').onclick=async()=>{closeModal();await toggleMute()};
    const details=root.querySelector('#menu-details');if(details)details.onclick=()=>{closeModal();editConversation()};
    const block=root.querySelector('#menu-block');if(block)block.onclick=()=>{closeModal();blockPeer(Number(c.peer_id))};
    const report=root.querySelector('#menu-report');if(report)report.onclick=()=>{closeModal();openReportDialog(Number(c.peer_id),0)};
    root.querySelector('#menu-disappearing').onclick=()=>{closeModal();editDisappearing(c)};
  });
}
function editDisappearing(c) {
  const currentValue=Number(c.disappearing_seconds||0);
  openModal(`<h2>Disappearing messages</h2><p class="muted-note">New messages in this conversation will be deleted from the server after the selected period. This setting does not remove copies or screenshots saved by recipients.</p><form id="disappearing-form"><select class="field" name="seconds"><option value="0">Off</option><option value="86400">24 hours</option><option value="604800">7 days</option><option value="2592000">30 days</option></select><div class="modal-actions"><button type="button" class="soft" id="cancel-disappearing">${t('Cancel')}</button><button class="primary">Save</button></div></form>`,root=>{
    root.querySelector('[name="seconds"]').value=String(currentValue);root.querySelector('#cancel-disappearing').onclick=closeModal;root.querySelector('#disappearing-form').onsubmit=async e=>{e.preventDefault();const seconds=Number(new FormData(e.target).get('seconds'));try{await api('disappearing_update',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({conversation_id:c.id,seconds})});c.disappearing_seconds=seconds;closeModal();notice('Message timer updated','success')}catch(x){notice(x.message,'error')}};
  });
}

async function toggleContact(userId,already) {
  try { await api(already?'contact_remove':'contact_add',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({user_id:userId})});notice(already?'Contact removed':'Added to contacts','success');if(current&&Number(current.peer_id)===Number(userId))current.is_contact=already?0:1;const listItem=conversations.find(x=>x.type==='direct'&&Number(x.peer_id)===Number(userId));if(listItem)listItem.is_contact=already?0:1;await loadConversations();const b=document.getElementById('contact-action');if(b)b.textContent=already?t('Add contact'):t('Remove contact'); }
  catch(e){notice(e.message,'error');}
}
async function toggleMute() {
  try {const muted=!Number(current.is_muted);await api('mute_conversation',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({conversation_id:current.id,muted})});current.is_muted=muted?1:0;notice(muted?'Conversation muted':'Notifications enabled','success');loadConversations();}
  catch(e){notice(e.message,'error');}
}
async function blockPeer(userId) {
  if(!confirm('Block this user? You will no longer be able to exchange direct messages.'))return;
  try {await api('block_user',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({user_id:userId})});notice('User blocked','success');current=null;document.getElementById('shell').classList.remove('in-chat');await loadConversations();}
  catch(e){notice(e.message,'error');}
}
let modalReturnFocus=null, modalKeyHandler=null;
function openModal(html, onReady) {
  const root=document.getElementById('modal-root');
  modalReturnFocus=document.activeElement;
  root.innerHTML=`<div class="modal-backdrop"><section class="modal" role="dialog" aria-modal="true" tabindex="-1">${html}</section></div>`;
  translateDOM(root);
  const dialog=root.querySelector('.modal');
  const title=dialog.querySelector('h2');
  if(title){title.id='pocketchat-modal-title';dialog.setAttribute('aria-labelledby',title.id);}
  root.querySelector('.modal-backdrop').onclick=e=>{if(e.target.classList.contains('modal-backdrop'))closeModal();};
  if(onReady)onReady(root);
  const focusables=()=>Array.from(dialog.querySelectorAll('button:not([disabled]),input:not([disabled]),select:not([disabled]),textarea:not([disabled]),a[href],[tabindex]:not([tabindex="-1"])')).filter(el=>el.offsetParent!==null);
  (focusables()[0]||dialog).focus();
  if(modalKeyHandler)document.removeEventListener('keydown',modalKeyHandler);
  modalKeyHandler=e=>{
    if(e.key==='Escape'){e.preventDefault();closeModal();return;}
    if(e.key!=='Tab')return;
    const list=focusables();if(!list.length){e.preventDefault();dialog.focus();return;}
    const first=list[0],last=list[list.length-1];
    if(e.shiftKey&&document.activeElement===first){e.preventDefault();last.focus();}
    else if(!e.shiftKey&&document.activeElement===last){e.preventDefault();first.focus();}
  };
  document.addEventListener('keydown',modalKeyHandler);
}
function closeModal(){
  const root=document.getElementById('modal-root');if(root)root.innerHTML='';
  if(modalKeyHandler){document.removeEventListener('keydown',modalKeyHandler);modalKeyHandler=null;}
  if(modalReturnFocus?.isConnected)modalReturnFocus.focus();modalReturnFocus=null;
}
function createRoom(type) {
  const label=type==='group'?'Group':'Channel';
  openModal(`<h2>Create ${label.toLowerCase()}</h2><form id="room-form"><label>Name</label><input class="field" name="title" required maxlength="80" placeholder="${label} name"><label>Members (optional; enter public IDs or usernames separated by commas)</label><input class="field" name="members" placeholder="PC-123..., username"><p class="muted-note">A newly created room is private to the people you add.</p><div class="modal-actions"><button type="button" class="soft" id="cancel">${t('Cancel')}</button><button class="primary">Create</button></div></form>`,root=>{
    root.querySelector('#cancel').onclick=closeModal;root.querySelector('#room-form').onsubmit=async e=>{e.preventDefault();const fd=new FormData(e.target);const identifiers=String(fd.get('members')||'').split(',').map(x=>x.trim()).filter(Boolean);let ids=[];
      try{for(const identifier of identifiers){const u=await api('users',{query:'&q='+encodeURIComponent(identifier)});const match=u.users.find(x=>x.public_id.toLowerCase()===identifier.toLowerCase()||x.username.toLowerCase()===identifier.toLowerCase());if(match)ids.push(match.id);else throw new Error('Could not find: '+identifier)}
        const d=await api('create_conversation',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({type,title:fd.get('title'),user_ids:ids})});closeModal();await loadConversations();const c=conversations.find(x=>Number(x.id)===Number(d.conversation_id));if(c)openConversation(c);notice(`${label} created`,'success');
      }catch(x){notice(x.message,'error')}};
  });
}
function editConversation() {
  const c=current;if(!c)return;
  openModal(`<h2>Conversation details</h2><form id="edit-room"><label>Name</label><input class="field" name="title" required maxlength="80" value="${esc(c.title||c.display_title)}"><label>Description</label><textarea class="field" name="description" maxlength="300">${esc(c.description||'')}</textarea><label>Group / channel photo</label><input class="field" type="file" name="avatar" accept="image/*"><div class="modal-actions"><button type="button" class="soft" id="cancel">${t('Cancel')}</button><button class="primary">Save</button></div></form>`,root=>{
    root.querySelector('#cancel').onclick=closeModal;root.querySelector('#edit-room').onsubmit=async e=>{e.preventDefault();const fd=new FormData(e.target);try{await api('conversation_update',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({conversation_id:c.id,title:fd.get('title'),description:fd.get('description')})});const f=fd.get('avatar');if(f&&f.size){const up=new FormData();up.append('target','conversation');up.append('conversation_id',c.id);up.append('avatar',f);await api('upload_avatar',{method:'POST',body:up});}closeModal();await loadConversations();const updated=conversations.find(x=>Number(x.id)===Number(c.id));if(updated)openConversation(updated);notice('Conversation updated','success')}catch(x){notice(x.message,'error')}};
  });
}
function renderContacts() {
  document.getElementById('main-panel').innerHTML=`<header class="page-head"><button class="iconbtn page-back" aria-label="Back">${icon('back',19,'directional-icon')}</button><div><h2>${t('Contacts')}</h2><p>People you have added to your contact list</p></div></header><div class="page-content"><div class="search-row"><input class="field" id="contact-search" type="search" aria-label="${t('Find people by ID, username or name')}" placeholder="${t('Find people by ID, username or name')}"><button class="primary" id="search-contact">Search</button></div><div id="contact-results"></div><h3>Your contacts</h3><div id="contacts-list" class="people-list">Loading…</div></div>`;
  translateDOM(document.getElementById('main-panel'));
  document.querySelector('.page-back').onclick=()=>navigate('chats');
  const runContactSearch=async()=>{const q=document.getElementById('contact-search').value.trim();if(!q)return;const token=++contactSearchToken;const btn=document.getElementById('search-contact');btn.disabled=true;try{const d=await api('users',{query:'&q='+encodeURIComponent(q)});if(token!==contactSearchToken||document.getElementById('contact-search')?.value.trim()!==q)return;document.getElementById('contact-results').innerHTML=d.users.map(u=>personRow(u,true)).join('')||'<p class="muted-note">No results.</p>';translateDOM(document.getElementById('contact-results'));wirePeople();}catch(e){notice(e.message,'error')}finally{btn.disabled=false}};
  document.getElementById('search-contact').onclick=runContactSearch;
  document.getElementById('contact-search').addEventListener('keydown',e=>{if(e.key==='Enter'){e.preventDefault();runContactSearch();}});
  loadContacts();
}
function personRow(u, addButton=false) {peopleCache.set(String(u.id),u);return `<div class="person-row">${u.avatar?`<span class="avatar"><img src="${imageUrl(u.id)}" alt="" onerror="this.remove()"></span>`:`<span class="avatar">${esc(initials(u.display_name))}</span>`}<span class="person-info"><b>${esc(u.display_name)}</b><small>@${esc(u.username)} · ${esc(u.public_id)} · Account #${Number(u.id)}</small>${u.bio?`<small>${esc(u.bio)}</small>`:''}</span><div class="person-actions"><button class="soft" data-chat="${u.id}">Message</button>${addButton?(Number(u.is_contact)?'<span class="contact-state">Added</span>':`<button class="soft" data-add="${u.id}">Add</button>`):`<button class="soft" data-remove="${u.id}">Remove</button>`}</div></div>`;}
async function loadContacts(){try{const d=await api('contacts');const root=document.getElementById('contacts-list');if(root){root.innerHTML=d.contacts.map(u=>personRow(u,false)).join('')||`<div class="empty">${t('No contacts yet')}</div>`;translateDOM(root);wirePeople();}}catch(e){notice(e.message,'error')}}
function wirePeople(){
  const root=document.getElementById('main-panel')||document;
  root.querySelectorAll('[data-chat]').forEach(b=>b.onclick=()=>{const u=peopleCache.get(String(b.dataset.chat));if(u)startDirect(u);else notice('User details are no longer available. Search again.','error')});
  root.querySelectorAll('[data-add]').forEach(b=>b.onclick=async()=>{
    const userId=Number(b.dataset.add);b.disabled=true;
    try{
      await api('contact_add',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({user_id:userId})});
      const person=peopleCache.get(String(userId));if(person)person.is_contact=1;
      b.replaceWith(Object.assign(document.createElement('span'),{className:'contact-state',textContent:'Added'}));
      translateDOM(root);notice('Contact added','success');await loadContacts();
    }catch(e){notice(e.message,'error');b.disabled=false;}
  });
  root.querySelectorAll('[data-remove]').forEach(b=>b.onclick=async()=>{b.disabled=true;try{await api('contact_remove',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({user_id:Number(b.dataset.remove)})});notice('Contact removed','success');await loadContacts()}catch(e){notice(e.message,'error')}finally{b.disabled=false}});
}
function renderProfile() {
  document.getElementById('main-panel').innerHTML=`<header class="page-head"><button class="iconbtn page-back" aria-label="Back">${icon('back',19,'directional-icon')}</button><div><h2>${t('Your profile')}</h2><p>Manage your profile photo and personal information</p></div></header><div class="page-content profile-page"><div class="profile-layout"><section class="profile-identity"><div class="profile-photo">${me.avatar?`<img src="${imageUrl(me.id)}" alt="Profile" onerror="this.hidden=true;this.nextElementSibling.hidden=false"><span class="profile-photo-fallback" hidden>${esc(initials(me.display_name))}</span>`:`<span>${esc(initials(me.display_name))}</span>`}<label class="photo-edit">${icon('camera',15)}<span>${t('Change photo')}</span><input type="file" id="profile-photo-input" aria-label="Change profile photo" hidden accept="image/*"></label></div><div class="profile-identity-copy"><b>${esc(me.display_name)}</b><small>@${esc(me.username)}</small><span class="profile-id-chip">${esc(me.public_id)}</span></div></section><form id="profile-form" class="settings-form profile-form-grid"><div class="profile-field"><label for="profile-display-name">${t('Display name')}</label><input id="profile-display-name" class="field" name="display_name" value="${esc(me.display_name)}" required maxlength="60"></div><div class="profile-field"><label for="profile-username">${t('Username')}</label><input id="profile-username" class="field" name="username" value="${esc(me.username)}" required maxlength="24"></div><div class="profile-field profile-field-full"><label for="profile-public-id">${t('Public ID')}</label><input id="profile-public-id" class="field" name="public_id" value="${esc(me.public_id)}" required maxlength="32"><small class="muted-note">Others can find you using this ID. Keep it unique.</small></div><div class="profile-field profile-field-full"><label for="profile-bio">${t('Description')}</label><textarea id="profile-bio" class="field" name="bio" maxlength="240" placeholder="${t('No description yet')}">${esc(me.bio||'')}</textarea></div><div class="profile-form-actions profile-field-full"><button class="primary" type="submit">${t('Save changes')}</button></div></form></div></div>`;
  translateDOM(document.getElementById('main-panel'));
  document.querySelector('.page-back').onclick=()=>navigate('chats');
  document.getElementById('profile-form').onsubmit=async e=>{e.preventDefault();const d=Object.fromEntries(new FormData(e.target));try{const r=await api('profile_update',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(d)});me=r.user;notice('Profile updated','success');renderProfile();}catch(x){notice(x.message,'error')}};
  document.getElementById('profile-photo-input').onchange=async e=>{const f=e.target.files[0];if(!f)return;const fd=new FormData();fd.append('target','user');fd.append('avatar',f);try{await api('upload_avatar',{method:'POST',body:fd});const b=await api('bootstrap');me=b.user;notice('Profile photo updated','success');renderProfile()}catch(x){notice(x.message,'error')}};
}
function renderSettings() {
  document.getElementById('main-panel').innerHTML=`<header class="page-head"><button class="iconbtn page-back" aria-label="Back">${icon('back',19,'directional-icon')}</button><div><h2>${t('Settings')}</h2><p>Personalize your PocketChat experience</p></div></header><div class="page-content settings-page">
    <section class="settings-card"><h3>${t('Appearance')}</h3><div class="setting-row"><div><b>Theme</b><small>Choose the interface appearance</small></div><select id="theme-select" class="field compact" aria-label="Theme"><option value="light" ${document.documentElement.dataset.theme==='light'?'selected':''}>${t('Light mode')}</option><option value="dark" ${document.documentElement.dataset.theme==='dark'?'selected':''}>${t('Dark mode')}</option></select></div><div class="setting-row"><div><b>${t('Language')}</b><small>Interface language</small></div><select id="language-select" class="field compact" aria-label="Interface language"><option value="en" ${lang()==='en'?'selected':''}>${t('English')}</option><option value="fa" ${lang()==='fa'?'selected':''}>${t('Persian')}</option></select></div></section>
    <section class="settings-card"><h3>${t('Account')}</h3><div class="account-summary"><div><b>${esc(me.display_name)}</b><small>@${esc(me.username)} · ${esc(me.public_id)}</small></div><button class="soft" id="edit-profile">Edit profile</button></div><div class="quick-actions"><button class="soft" id="open-contacts">${t('Contacts')}</button><button class="soft" id="logout">Sign out</button></div><div class="quick-actions"><button class="soft" id="export-account">Export my data</button><button class="soft danger-action" id="delete-account">Delete account</button></div></section>
    <section class="settings-card"><h3>Workspace</h3><div class="quick-actions"><button class="soft" id="create-group">${icon('users',16)} ${t('Create group')}</button><button class="soft" id="create-channel">${icon('hash',16)} ${t('Create channel')}</button></div><p class="muted-note">Create and manage your groups and channels from here.</p></section>
    <section class="settings-card"><h3>${t('Folders')}</h3><form id="folder-form" class="inline-form"><input class="field" name="name" maxlength="32" placeholder="New folder name" required><button class="primary">${t('Add folder')}</button></form><div class="folder-manage">${folders.map(f=>`<div><span>${esc(f.name)}</span><button class="soft" data-delete-folder="${f.id}">Delete</button></div>`).join('')||'<p class="muted-note">No folders created yet.</p>'}</div></section>
    <section class="settings-card"><h3>${t('Notifications')}</h3><p class="muted-note">Browser notifications require HTTPS and permission. They are not delivered after the browser is fully closed in this hosting-only version.</p><div class="setting-row"><span>Enable in-app notifications</span><input type="checkbox" id="pref-notifications" aria-label="Enable in-app notifications" ${Number(me.notifications_enabled)!==0?'checked':''}></div><div class="setting-row"><span>Show message preview in notifications</span><input type="checkbox" id="pref-preview" aria-label="Show message preview in notifications" ${Number(me.notification_preview)===1?'checked':''}></div><button class="soft" id="enable-notifications">${t('Enable browser notifications')}</button></section>
    <section class="settings-card"><h3>${t('Privacy & security')}</h3><div class="setting-row"><span>Send read receipts</span><input type="checkbox" id="pref-read-receipts" aria-label="Send read receipts" ${Number(me.read_receipts)!==0?'checked':''}></div><div class="setting-row"><div><b>Profile photo visibility</b><small>Who can see your profile photo</small></div><select id="privacy-avatar" class="field compact" aria-label="Profile photo visibility"><option value="everyone" ${me.avatar_visibility==='everyone'?'selected':''}>Everyone</option><option value="contacts" ${me.avatar_visibility==='contacts'?'selected':''}>My contacts</option><option value="nobody" ${me.avatar_visibility==='nobody'?'selected':''}>Nobody</option></select></div><div class="setting-row"><div><b>Last seen visibility</b><small>Who can see your last activity</small></div><select id="privacy-last-seen" class="field compact" aria-label="Last seen visibility"><option value="everyone" ${me.last_seen_visibility==='everyone'?'selected':''}>Everyone</option><option value="contacts" ${me.last_seen_visibility==='contacts'?'selected':''}>My contacts</option><option value="nobody" ${me.last_seen_visibility==='nobody'?'selected':''}>Nobody</option></select></div><div class="setting-row"><div><b>About visibility</b><small>Who can see your profile description</small></div><select id="privacy-bio" class="field compact" aria-label="About visibility"><option value="everyone" ${me.bio_visibility==='everyone'?'selected':''}>Everyone</option><option value="contacts" ${me.bio_visibility==='contacts'?'selected':''}>My contacts</option><option value="nobody" ${me.bio_visibility==='nobody'?'selected':''}>Nobody</option></select></div><div class="security-panel"><div><b>Two-step verification (TOTP)</b><small>${Number(me.totp_enabled)===1?'Enabled · required during sign-in':'Add an authenticator app as a second factor'}</small></div><button class="soft" id="twofa-action">${Number(me.totp_enabled)===1?'Disable':'Set up'}</button></div><div class="security-panel"><div><b>Active sessions</b><small>Review and revoke browsers signed in to your account</small></div><button class="soft" id="load-sessions">Manage</button></div><div id="sessions-list" class="people-list"></div><button class="soft" id="blocked-list">${t('Blocked users')}</button><div id="blocked-users" class="people-list"></div><p class="muted-note"><a href="api.php?action=privacy_policy" target="_blank" rel="noopener">Privacy notice</a> · Messages are not end-to-end encrypted in this release.</p></section>
    ${['owner','admin'].includes(me.role)?`<section class="settings-card"><h3>${t('Administrator')}</h3><p class="muted-note">Manage membership requests, network bans, abuse reports and public access.</p><button class="primary" id="open-admin">Open administrator panel</button></section>`:''}
  </div>`;
  translateDOM(document.getElementById('main-panel'));
  document.querySelector('.page-back').onclick=()=>navigate('chats');
  document.getElementById('theme-select').onchange=e=>setTheme(e.target.value);
  document.getElementById('language-select').onchange=e=>setLanguage(e.target.value);
  document.getElementById('edit-profile').onclick=()=>navigate('profile');
  document.getElementById('open-contacts').onclick=()=>navigate('contacts');
  document.getElementById('logout').onclick=async()=>{if(!confirm('Sign out of PocketChat?'))return;try{await api('logout',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({})});location.reload()}catch(x){notice(x.message,'error')}};
  document.getElementById('create-group').onclick=()=>createRoom('group');document.getElementById('create-channel').onclick=()=>createRoom('channel');
  document.getElementById('folder-form').onsubmit=async e=>{e.preventDefault();const name=new FormData(e.target).get('name');try{await api('folder_create',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({name})});await loadFolders();renderSettings();notice('Folder created','success')}catch(x){notice(x.message,'error')}};
  document.querySelectorAll('[data-delete-folder]').forEach(b=>b.onclick=async()=>{if(!confirm('Delete this folder? Chats will remain.'))return;try{await api('folder_delete',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({folder_id:Number(b.dataset.deleteFolder)})});await loadFolders();folderFilter='all';renderFolderTabs();renderSettings();await loadConversations()}catch(x){notice(x.message,'error')}});
  document.getElementById('enable-notifications').onclick=enableNotifications;
  document.getElementById('blocked-list').onclick=loadBlockedUsers;
  document.getElementById('twofa-action').onclick=()=>Number(me.totp_enabled)===1?disableTwoFactor():beginTwoFactor();
  document.getElementById('load-sessions').onclick=loadSessions;
  document.getElementById('export-account').onclick=()=>{window.location.href='api.php?action=account_export';};
  document.getElementById('delete-account').onclick=confirmDeleteAccount;
  for(const id of ['pref-notifications','pref-preview','pref-read-receipts'])document.getElementById(id).onchange=saveSecurityPreferences;
  for(const id of ['privacy-avatar','privacy-last-seen','privacy-bio'])document.getElementById(id).onchange=savePrivacyPreferences;
  if(document.getElementById('open-admin'))document.getElementById('open-admin').onclick=()=>{view='admin';renderAdmin()};
}
async function saveSecurityPreferences(){
  const body={read_receipts:document.getElementById('pref-read-receipts').checked,notifications_enabled:document.getElementById('pref-notifications').checked,notification_preview:document.getElementById('pref-preview').checked};
  try{const r=await api('security_preferences',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)});Object.assign(me,r);notice('Privacy preferences saved','success')}catch(e){notice(e.message,'error')}
}
async function savePrivacyPreferences(){
  const body={avatar_visibility:document.getElementById('privacy-avatar').value,last_seen_visibility:document.getElementById('privacy-last-seen').value,bio_visibility:document.getElementById('privacy-bio').value};
  try{const r=await api('privacy_preferences',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)});Object.assign(me,r);notice('Visibility settings saved','success')}catch(e){notice(e.message,'error')}
}
async function beginTwoFactor(){
  const password=prompt('Enter your current password to start setup.');if(password===null)return;
  try{const d=await api('twofa_begin',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({password})});
    openModal(`<h2>Set up two-step verification</h2><p>In your authenticator app, add an account manually and enter this secret key:</p><pre class="secret-key">${esc(d.secret)}</pre><p class="muted-note">The setup link is: ${esc(d.otpauth_uri)}</p><form id="twofa-setup-form"><label>6-digit code</label><input class="field" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required><div class="modal-actions"><button type="button" class="soft" id="cancel-2fa">Cancel</button><button class="primary">Confirm and enable</button></div></form>`,root=>{
      root.querySelector('#cancel-2fa').onclick=closeModal;root.querySelector('#twofa-setup-form').onsubmit=async e=>{e.preventDefault();const code=new FormData(e.target).get('code');try{const result=await api('twofa_confirm',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({password,code})});closeModal();openModal(`<h2>Save your recovery codes</h2><p>These codes are shown once. Store them somewhere private. Each code can be used one time if you lose your authenticator.</p><pre class="recovery-codes">${result.recovery_codes.map(esc).join('\n')}</pre><div class="modal-actions"><button class="primary" id="recovery-done">I saved them</button></div>`,r=>r.querySelector('#recovery-done').onclick=()=>closeModal());const b=await api('bootstrap');me=b.user;notice('Two-step verification enabled','success');}catch(x){notice(x.message,'error')}};
    });
  }catch(e){notice(e.message,'error')}
}
async function disableTwoFactor(){
  const password=prompt('Enter your current password.');if(password===null)return;const code=prompt('Enter the current 6-digit authenticator code.');if(code===null)return;
  try{await api('twofa_disable',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({password,code})});const b=await api('bootstrap');me=b.user;renderSettings();notice('Two-step verification disabled','success')}catch(e){notice(e.message,'error')}
}
async function loadSessions(){
  try{const d=await api('sessions');const root=document.getElementById('sessions-list');root.innerHTML=d.sessions.map(s=>`<div class="session-row"><div><b>${s.is_current?'This device':'Signed-in device'}</b><small>${esc(s.user_agent||'Unknown browser')}</small><small>${esc(s.ip||'IP unavailable')} · Last active ${esc(s.last_activity_at)}</small><small>Expires ${esc(s.expires_at)}</small></div>${s.is_current?'<span class="status approved">Current</span>':`<button class="soft" data-revoke-session="${s.id}">Revoke</button>`}</div>`).join('')||'<p class="muted-note">No active sessions found.</p>';root.querySelectorAll('[data-revoke-session]').forEach(b=>b.onclick=async()=>{try{await api('session_revoke',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:Number(b.dataset.revokeSession)})});await loadSessions();notice('Session revoked','success')}catch(e){notice(e.message,'error')}})}catch(e){notice(e.message,'error')}
}
async function confirmDeleteAccount(){
  if(!confirm('Delete your account and the messages you sent? This cannot be undone.'))return;
  let new_owner_id=0;if(me.role==='owner'){new_owner_id=Number(prompt('Before deleting the owner account, enter the numeric Account # of an approved administrator who will become the new owner. You can find it in the Administrator panel.','0')||0);if(!new_owner_id)return;}
  const password=prompt('Enter your current password to confirm deletion.');if(password===null)return;
  let code='';if(Number(me.totp_enabled)===1){code=prompt('Enter your 6-digit authenticator code.');if(code===null)return;}
  try{await api('account_delete',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({password,code,new_owner_id})});alert('Your account has been deleted.');location.reload()}catch(e){notice(e.message,'error')}
}
async function loadBlockedUsers(){try{const d=await api('blocks');const root=document.getElementById('blocked-users');root.innerHTML=d.users.map(u=>`<div class="person-row">${u.avatar?`<span class="avatar"><img src="${imageUrl(u.id)}" alt="" onerror="this.remove()"></span>`:`<span class="avatar">${esc(initials(u.display_name))}</span>`}<span class="person-info"><b>${esc(u.display_name)}</b><small>${esc(u.public_id)}</small></span><button class="soft" data-unblock="${u.id}">Unblock</button></div>`).join('')||'<p class="muted-note">No blocked users.</p>';root.querySelectorAll('[data-unblock]').forEach(b=>b.onclick=async()=>{try{await api('unblock_user',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({user_id:Number(b.dataset.unblock)})});loadBlockedUsers();notice('User unblocked','success')}catch(x){notice(x.message,'error')}})}catch(e){notice(e.message,'error')}}
async function enableNotifications(){if(!('Notification'in window)){notice('This browser does not support notifications.','error');return;}try{const permission=await Notification.requestPermission();notice(permission==='granted'?'Browser notifications enabled':`Notification permission: ${permission}`,permission==='granted'?'success':'info')}catch(e){notice(e.message,'error')}}
async function loadNotifications(initial=false){
  if(notificationLoadInFlight)return;
  notificationLoadInFlight=true;
  try {
    const d=await api('notifications',{query:'&after='+lastNotificationId});
    if(initial){lastNotificationId=Math.max(lastNotificationId,Number(d.latest_id||0));notificationBooted=true;return;}
    for(const n of d.notifications){
      lastNotificationId=Math.max(lastNotificationId,Number(n.id));
      // Do not generate a stream of in-app toast popups. Native notifications are only
      // shown when the app is in the background and the user has granted permission.
      if(notificationBooted&&'Notification'in window&&Notification.permission==='granted'&&document.visibilityState==='hidden'){
        const conversationId=Number(n.payload?.conversation_id||0), now=Date.now();
        const previous=conversationId?Number(nativeNoticeTimes.get(conversationId)||0):0;
        if(!conversationId||now-previous>12000){
          if(conversationId)nativeNoticeTimes.set(conversationId,now);
          let browserNotice;try{browserNotice=new Notification(n.title,{body:n.body,icon:'assets/logo.webp',tag:conversationId?'conversation-'+conversationId:'notification-'+n.id,renotify:false});}catch{continue;}
          browserNotice.onclick=()=>{window.focus();handleNotification(n)};
        }
      }
    }
    notificationBooted=true;
  } catch(e) { /* background notification polling must never interrupt messaging */ }
  finally { notificationLoadInFlight=false; }
}
function handleNotification(n){api('notification_read',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:n.id})}).catch(()=>{});if(n.payload?.conversation_id){loadConversations().then(()=>{const c=conversations.find(x=>Number(x.id)===Number(n.payload.conversation_id));if(c)openConversation(c)});}else if(n.type==='join_request'&&['owner','admin'].includes(me.role)){view='admin';document.getElementById('shell').classList.remove('in-chat');document.getElementById('shell').classList.add('page-open');setActiveNav();renderAdmin();}}
async function renderAdmin(){
  const main=document.getElementById('main-panel');main.innerHTML=`<header class="page-head"><button class="iconbtn page-back" aria-label="Back">${icon('back',19,'directional-icon')}</button><div><h2>Administrator panel</h2><p>Membership, network access, abuse reports and system readiness</p></div></header><div class="page-content admin-page">
    <section class="settings-card"><h3>Registration access</h3><p class="muted-note">Public access allows new users to submit registration requests. Private access closes new registration.</p><div class="setting-row"><b id="registration-label">Loading…</b><label class="switch"><input type="checkbox" id="registration-toggle" aria-label="Public registration"><span></span></label></div></section>
    <section class="settings-card"><h3>Membership requests and users</h3><div id="admin-users">Loading…</div></section>
    <section class="settings-card"><h3>Abuse reports</h3><p class="muted-note">Review user reports submitted from conversations and message menus.</p><div id="admin-reports">Loading…</div></section>
    <section class="settings-card"><h3>IP address bans</h3><p class="muted-note">Block a network IP address instead of a user account ID. The server checks REMOTE_ADDR during login and authenticated requests.</p><form id="ip-ban-form" class="inline-form"><input class="field" name="ip" placeholder="IPv4 or IPv6 address" required><input class="field" name="reason" placeholder="Reason (optional)"><button class="primary">Ban IP</button></form><div id="ip-ban-list">Loading…</div></section>
    <section class="settings-card"><h3>Hosting readiness</h3><p class="muted-note">A lightweight self-check of this PHP hosting account. It does not perform an external TLS audit or uptime guarantee.</p><button class="soft" id="refresh-health">Run system check</button><div id="health-result"></div></section>
    <section class="settings-card"><h3>Backup</h3><p class="muted-note">Download a database, uploaded files and encryption-key archive. Keep it outside the server in a private location; this archive is not encrypted by PocketChat.</p><button class="soft" id="download-backup">Download backup (.tar)</button></section>
  </div>`;
  translateDOM(main);
  document.querySelector('.page-back').onclick=()=>navigate('settings');
  try{const s=await api('admin_settings');const toggle=document.getElementById('registration-toggle');toggle.checked=s.public_registration;document.getElementById('registration-label').textContent=s.public_registration?'Public registration enabled':'Private registration enabled';toggle.onchange=async()=>{try{await api('admin_settings_update',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({public_registration:toggle.checked})});document.getElementById('registration-label').textContent=toggle.checked?'Public registration enabled':'Private registration enabled';notice('Access settings updated','success')}catch(e){notice(e.message,'error')}};}catch(e){notice(e.message,'error')}
  document.getElementById('ip-ban-form').onsubmit=async e=>{e.preventDefault();const d=Object.fromEntries(new FormData(e.target));try{await api('admin_ip_ban',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(d)});e.target.reset();loadIpBans();notice('IP address blocked','success')}catch(x){notice(x.message,'error')}};
  document.getElementById('refresh-health').onclick=loadAdminHealth;
  document.getElementById('download-backup').onclick=()=>{window.location.href='api.php?action=admin_backup'};
  loadAdminUsers();loadIpBans();loadAdminReports();loadAdminHealth();
}
async function loadAdminHealth(){
  try{const d=await api('admin_health');const checks=[['PHP version',d.php_version],['HTTPS',d.https?'Enabled':'Not detected'],['PDO SQLite',d.pdo_sqlite?'Available':'Missing'],['Fileinfo',d.fileinfo?'Available':'Missing'],['OpenSSL',d.openssl?'Available':'Missing'],['Private storage',d.private_storage_writable&&d.private_storage_outside_web_root?'Outside web root · writable':'Check folder permissions'],['Database',d.database_exists?'Available':'Missing'],['PHP upload limit',d.upload_max_filesize],['PHP POST limit',d.post_max_size],['PHP memory limit',d.memory_limit]];const root=document.getElementById('health-result');if(root)root.innerHTML=`<div class="health-grid">${checks.map(([k,v])=>`<div><small>${esc(k)}</small><b>${esc(v)}</b></div>`).join('')}</div>`}catch(e){notice(e.message,'error')}
}
async function loadAdminReports(){
  try{const d=await api('admin_reports');const root=document.getElementById('admin-reports');if(!root)return;root.innerHTML=d.reports.map(r=>`<div class="report-row"><div><b>#${r.id} · ${esc(r.reason)}</b><small>By ${esc(r.reporter_name)} (${esc(r.reporter_public_id)}) → ${esc(r.target_name||'Unknown user')}</small>${r.reported_message?`<p>${esc(r.reported_message)}</p>`:''}${r.details?`<p>${esc(r.details)}</p>`:''}<small>${esc(r.created_at)}</small></div><div class="report-actions"><span class="status ${esc(r.status)}">${esc(r.status)}</span><select class="field compact" data-report-status="${r.id}"><option value="open" ${r.status==='open'?'selected':''}>Open</option><option value="reviewing" ${r.status==='reviewing'?'selected':''}>Reviewing</option><option value="resolved" ${r.status==='resolved'?'selected':''}>Resolved</option><option value="dismissed" ${r.status==='dismissed'?'selected':''}>Dismissed</option></select></div></div>`).join('')||'<p class="muted-note">No abuse reports have been submitted.</p>';root.querySelectorAll('[data-report-status]').forEach(sel=>sel.onchange=async()=>{try{await api('admin_report_update',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:Number(sel.dataset.reportStatus),status:sel.value})});notice('Report status updated','success')}catch(e){notice(e.message,'error')}})}catch(e){notice(e.message,'error')}
}
async function loadAdminUsers(){try{const d=await api('admin_users');const root=document.getElementById('admin-users');root.innerHTML=d.users.map(u=>`<div class="admin-user"><div><b>${esc(u.display_name)}</b><small>@${esc(u.username)} · ${esc(u.public_id)} · Account #${Number(u.id)}</small>${u.last_ip?`<small>Last successful IP: ${esc(u.last_ip)} <button class="soft" data-ban-user-ip="${esc(u.last_ip)}">Ban this IP</button></small>`:'<small>No successful login IP recorded</small>'}<span class="status ${esc(u.status)}">${esc(u.status)}</span></div>${u.role==='owner'?'<b>Owner</b>':`<div class="admin-user-actions">${u.status==='pending'?`<button class="soft" data-user-status="approved" data-id="${u.id}">Approve</button><button class="soft" data-user-status="rejected" data-id="${u.id}">Reject</button>`:u.status==='blocked'?`<button class="soft" data-user-status="approved" data-id="${u.id}">Restore account</button>`:u.status==='rejected'?`<button class="soft" data-user-status="approved" data-id="${u.id}">Approve</button>`:'<small>—</small>'}${me.role==='owner'?`<button class="soft" data-user-role="${u.role==='admin'?'user':'admin'}" data-id="${u.id}">${u.role==='admin'?'Remove admin':'Make admin'}</button>`:''}</div>`}</div>`).join('');translateDOM(root);root.querySelectorAll('[data-ban-user-ip]').forEach(b=>b.onclick=async()=>{if(!confirm('Ban the last successful login IP? Other people sharing this IP may also lose access.'))return;try{await api('admin_ip_ban',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({ip:b.dataset.banUserIp,reason:'Banned from user moderation list'})});loadIpBans();notice('IP address blocked','success')}catch(e){notice(e.message,'error')}});root.querySelectorAll('[data-user-status]').forEach(b=>b.onclick=async()=>{try{await api('admin_action',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:Number(b.dataset.id),status:b.dataset.userStatus})});loadAdminUsers()}catch(e){notice(e.message,'error')}});root.querySelectorAll('[data-user-role]').forEach(b=>b.onclick=async()=>{try{await api('admin_action',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:Number(b.dataset.id),role:b.dataset.userRole})});loadAdminUsers()}catch(e){notice(e.message,'error')}})}catch(e){notice(e.message,'error')}}
async function loadIpBans(){try{const d=await api('admin_ip_bans');const root=document.getElementById('ip-ban-list');root.innerHTML=d.bans.map(b=>`<div class="ip-row"><span><b>${esc(b.ip)}</b><small>${esc(b.reason||'No reason')} · ${esc(b.created_at)}</small></span><button class="soft" data-unban-ip="${b.id}">Unban</button></div>`).join('')||'<p class="muted-note">No IP addresses are blocked.</p>';translateDOM(root);root.querySelectorAll('[data-unban-ip]').forEach(b=>b.onclick=async()=>{try{await api('admin_ip_unban',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:Number(b.dataset.unbanIp)})});loadIpBans()}catch(e){notice(e.message,'error')}})}catch(e){notice(e.message,'error')}}
async function start(){theme();try{const d=await api('bootstrap');csrf=d.csrf;me=d.user;registrationOpen=!!(d.registration_available??d.public_registration);registrationIsFirstRun=!!d.first_run;if(!me){authView(registrationIsFirstRun);return;}shell();}catch(e){app.innerHTML=`<section class="auth"><div class="auth-brand"><img class="auth-logo" src="assets/logo.webp" alt="PocketChat"><h1>PocketChat</h1></div><p>Not installed. Open <a href="install.php">install.php</a> to set up the first owner account.</p><p class="muted-note">${esc(e.message)}</p></section>`;}}
start();
