/**
 * jsdom regression for the built forum bundle (js/dist/forum.js).
 * Stubs the Flarum registry (app/Component/extend/...) and mithril,
 * then renders the progress page and the in-thread sidebar for
 * neighbour / handler / guest actors.
 *
 * Run:  cd js && npm ci && npm run build && npm i --no-save jsdom
 *       node ../tests/forum.test.js
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require(path.join(__dirname, '..', 'js', 'node_modules', 'jsdom'));
const m = require(path.join(__dirname, '..', 'js', 'node_modules', 'mithril'));
const code = fs.readFileSync(path.join(__dirname, '..', 'js', 'dist', 'forum.js'), 'utf8');

let failures = 0;
function check(name, cond) {
  console.log((cond ? 'ok   ' : 'FAIL ') + name);
  if (!cond) failures++;
}
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

const publicRow = {
  id: 101, title: '厨房水管漏水', user_id: null, username: null, is_mine: false,
  can_manage: false, status: 'processing', status_label: '处理中',
  status_since: '2026-12-27 10:00:00',
  history: [
    { status: 'pending', status_label: '已受理', at: '2026-12-27 09:00:00' },
    { status: 'processing', status_label: '处理中', at: '2026-12-27 10:00:00' },
  ],
  category_label: '水电', urgency_label: '紧急', contact: null,
  appointment_at: null, assignee_id: null, residence: null,
  comment_count: 2, created_at: '2026-12-27 09:00:00',
};
const handlerRow = {
  ...publicRow, user_id: 7, username: 'neighbour7', can_manage: true,
  contact: '13800000000', appointment_at: '2026-12-28 09:00:00',
  residence: { id: 5, community: '某小区', building: '1栋', unit: '1单元', room_no: '101' },
};

function loadApp({ user, request }) {
  const dom = new JSDOM('<!doctype html><body><div id="root"></div></body>', { url: 'https://example.test/repairs' });
  global.window = dom.window;
  global.document = dom.window.document;
  global.m = m;
  m.route.set = () => {};
  m.redraw = () => {};

  class Component { oninit(vnode) { this.attrs = (vnode && vnode.attrs) || {}; } }
  class Notification extends Component {}
  class NotificationGrid extends Component {}
  class DiscussionPage extends Component {}
  const sidebarFns = [];
  const extend = (obj, method, fn) => { if (method === 'sidebarItems') sidebarFns.push(fn); };
  const attrs = {
    hooeyRepairParentTagId: 4, hooeyRepairParentTagSlug: 'property-service',
    hooeyRepairStatusTagIds: {}, hooeyRepairStatusTagSlugs: {},
    hooeyRepairHandlerGroupId: 10, hooeyRepairHandlerGroupName: '物业服务',
    hooeyRepairRequireVerified: true, hooeyRepairPublicProgress: true,
    hooeyRepairPublicGuest: false,
  };
  let initializer = null;
  const app = {
    routes: {}, notificationComponents: {},
    initializers: { add: (name, fn) => { initializer = fn; } },
    forum: { attribute: (k) => attrs[k] },
    session: { user },
    store: { all: () => [] },
    translator: { trans: (k) => k },
    request,
    confirm: async () => true,
  };
  const registry = {
    'forum/app': { __esModule: true, default: app },
    'common/Component': { __esModule: true, default: Component },
    'common/extend': { extend },
    'forum/components/DiscussionPage': { __esModule: true, default: DiscussionPage },
    'forum/components/Notification': { __esModule: true, default: Notification },
    'forum/components/NotificationGrid': { __esModule: true, default: NotificationGrid },
  };
  global.flarum = { reg: { get: (ns, name) => registry[name] } };
  eval(code);
  initializer();
  return { app, dom, sidebarFns };
}

function render(dom, vnode) {
  const el = dom.window.document.getElementById('root');
  m.render(el, vnode);
  return el.innerHTML;
}
const neighbour = { id: () => '2', isAdmin: () => false, groups: () => [] };
const admin = { id: () => '1', isAdmin: () => true, groups: () => [] };

(async () => {
  // 1. Neighbour: public progress list, no private fields, no buttons.
  let ctx = loadApp({
    user: neighbour,
    request: async () => ({
      data: [publicRow],
      meta: { scope: 'public', total: 1, counts_by_status: { pending: 1, processing: 1, done: 2 },
        status_options: [{ status: 'pending', name: '已受理' }, { status: 'processing', name: '处理中' }, { status: 'done', name: '已完成' }] },
    }),
  });
  let Page = ctx.app.routes['hooey.repairs'].component;
  let page = new Page(); page.oninit({});
  await sleep(20);
  let html = render(ctx.dom, page.view());
  check('neighbour sees 维修进度 + counts', html.includes('维修进度') && html.includes('已受理 1') && html.includes('已完成 2'));
  check('neighbour sees title/status/steps/times', html.includes('厨房水管漏水') && html.includes('处理中') && html.includes('2026-12-27 09:00'));
  check('neighbour sees no phone/room/contact', !html.includes('13800000000') && !html.includes('1栋') && !html.includes('联系方式：') && !html.includes('预约上门'));
  check('neighbour has no status-change buttons (filter only)', !/disabled[^>]*>处理中<\/button>/.test(html));

  // 2. Handler: private fields + three status buttons, current disabled.
  ctx = loadApp({
    user: admin,
    request: async () => ({
      data: [handlerRow],
      meta: { scope: 'all', total: 1, counts_by_status: { pending: 0, processing: 1, done: 0 },
        status_options: [{ status: 'pending', name: '已受理' }, { status: 'processing', name: '处理中' }, { status: 'done', name: '已完成' }] },
    }),
  });
  Page = ctx.app.routes['hooey.repairs'].component;
  page = new Page(); page.oninit({});
  await sleep(20);
  html = render(ctx.dom, page.view());
  check('handler sees contact + room', html.includes('13800000000') && html.includes('1栋1单元101'));
  check('handler sees 3 status buttons', (html.match(/<button/g) || []).length >= 3 && html.includes('>已受理</button>') && html.includes('>已完成</button>'));
  check('handler current status button disabled', /disabled[^>]*>处理中<\/button>/.test(html));

  // 3. Guest denied by API -> login prompt, no data.
  ctx = loadApp({ user: null, request: async () => { throw { response: { errors: [{ detail: 'denied' }] } }; } });
  Page = ctx.app.routes['hooey.repairs'].component;
  page = new Page(); page.oninit({});
  await sleep(20);
  html = render(ctx.dom, page.view());
  check('guest sees login prompt', html.includes('请先登录后查看维修进度'));

  // 4/5/6. In-thread sidebar.
  async function sidebar(user, row) {
    const c = loadApp({
      user,
      request: async (opts) => {
        if (opts.url.includes('discussion_id=')) return { data: row ? [row] : [] };
        throw new Error('unexpected ' + opts.url);
      },
    });
    const items = { added: null, add(name, vnode) { this.added = vnode; } };
    const discussion = { id: () => '101', tags: () => [{ id: () => '4' }] };
    c.sidebarFns[0].call({ discussion }, items); // first call starts fetch
    await sleep(20);
    c.sidebarFns[0].call({ discussion }, items); // second call renders
    return items.added ? render(c.dom, items.added) : '';
  }
  html = await sidebar(neighbour, publicRow);
  check('sidebar neighbour sees status steps', html.includes('维修状态') && html.includes('已受理') && html.includes('处理中') && html.includes('全部维修进度'));
  check('sidebar neighbour no buttons/phone', !html.includes('<button') && !html.includes('13800000000'));
  html = await sidebar(admin, handlerRow);
  check('sidebar handler sees buttons', html.includes('>已受理</button>') && html.includes('>已完成</button>'));
  html = await sidebar(neighbour, null);
  check('sidebar ordinary post: no status box', html === '');
  html = await sidebar(null, publicRow);
  check('sidebar guest viewing thread sees status', html.includes('维修状态') && !html.includes('<button'));

  console.log(failures ? failures + ' FAILURES' : 'ALL PASS');
  process.exit(failures ? 1 : 0);
})();
