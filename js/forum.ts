import app from 'flarum/forum/app';
import Component from 'flarum/common/Component';
import { extend } from 'flarum/common/extend';
import DiscussionPage from 'flarum/forum/components/DiscussionPage';
import Notification from 'flarum/forum/components/Notification';
import NotificationGrid from 'flarum/forum/components/NotificationGrid';
import m from 'mithril';

// No hardcoded tag/group IDs: the backend serializes the resolved
// config (parent/status tag IDs found by slug, handler group found by
// name) into the forum payload. Slug lookup in the tag store is only a
// fallback if serialization is unavailable.
type RepairStatusKey = 'pending' | 'processing' | 'done';
const STATUS_KEYS: RepairStatusKey[] = ['pending', 'processing', 'done'];
const STATUS_LABELS: Record<string, string> = { pending: '待处理', processing: '处理中', done: '已完成' };
const NEXT_STATUSES: Record<string, RepairStatusKey[]> = {
  pending: ['processing'],
  processing: ['done'],
  done: ['processing'],
};
const CATEGORIES: Record<string, string> = {
  plumbing_electric: '水电',
  door_window_lock: '门窗锁具',
  elevator: '电梯',
  public_facility: '公共设施',
  wall_floor: '墙面地面',
  other: '其他',
};
const URGENCIES: Record<string, string> = { low: '不紧急', normal: '一般', high: '紧急', urgent: '非常紧急' };

const CARD_STYLE: Record<string, string> = {
  border: '1px solid rgba(127,127,127,0.3)',
  borderRadius: '8px',
  padding: '12px',
  marginBottom: '12px',
};
const INPUT_STYLE: Record<string, string> = { width: '100%', boxSizing: 'border-box', fontSize: '16px' };

function forumAttr(name: string): any {
  try {
    return (app as any).forum.attribute(name);
  } catch (e) {
    return null;
  }
}

function tagIdBySlug(slug: string | null): string | null {
  if (!slug) return null;
  try {
    const tags = (app as any).store.all('tags') || [];
    const found = tags.find((t: any) => t.slug && t.slug() === slug);
    return found ? String(found.id()) : null;
  } catch (e) {
    return null;
  }
}

function parentTagId(): string | null {
  const id = forumAttr('hooeyRepairParentTagId');
  if (id) return String(id);
  return tagIdBySlug(forumAttr('hooeyRepairParentTagSlug') || 'property');
}

function statusTagIds(): Record<string, string | null> {
  const ids = forumAttr('hooeyRepairStatusTagIds') || {};
  const slugs = forumAttr('hooeyRepairStatusTagSlugs') || {};
  const out: Record<string, string | null> = {};
  STATUS_KEYS.forEach((key) => {
    out[key] = ids[key] ? String(ids[key]) : tagIdBySlug(slugs[key] || 'repair-' + key);
  });
  return out;
}

function currentUserIsRepairHandler(): boolean {
  const user = (app as any).session.user;
  if (!user) return false;
  try {
    if (typeof user.isAdmin === 'function' && user.isAdmin()) return true;
  } catch (e) {
    // fall through to group check
  }
  try {
    const handlerId = forumAttr('hooeyRepairHandlerGroupId');
    const handlerName = forumAttr('hooeyRepairHandlerGroupName') || '物业服务';
    return (user.groups() || []).some((g: any) => {
      if (handlerId && String(g.id()) === String(handlerId)) return true;
      const names = [g.nameSingular && g.nameSingular(), g.namePlural && g.namePlural(), g.name && g.name()];
      return names.includes(handlerName);
    });
  } catch (e) {
    return false;
  }
}

function apiError(err: any, fallback: string): string {
  try {
    const detail = err && err.response && err.response.errors && err.response.errors[0] && err.response.errors[0].detail;
    if (detail) return detail;
  } catch (e) {
    // use fallback
  }
  return fallback;
}

class RepairsPage extends Component {
  loading: boolean = true;
  items: any[] = [];
  meta: any = null;
  status: string = '';
  q: string = '';
  page: number = 1;
  error: string | null = null;

  oninit(vnode: any) {
    super.oninit(vnode);
    if (!(app as any).session.user) {
      this.loading = false;
      return;
    }
    this.fetch();
  }

  fetch() {
    this.loading = true;
    this.error = null;
    const params: string[] = [`page=${this.page}`, 'per_page=50'];
    if (this.status) params.push(`status=${encodeURIComponent(this.status)}`);
    if (this.q.trim()) params.push(`q=${encodeURIComponent(this.q.trim())}`);
    (app as any).request({ method: 'GET', url: '/api/hooey/repairs?' + params.join('&') }).then(
      (res: any) => {
        this.items = res.data || [];
        this.meta = res.meta || null;
        this.loading = false;
        m.redraw();
      },
      (err: any) => {
        this.error = apiError(err, '加载失败，请刷新重试。');
        this.loading = false;
        m.redraw();
      }
    );
  }

  view() {
    if (!(app as any).session.user) {
      return m('div.container', [m('h2', '维修列表'), m('p', '请先登录后查看。')]);
    }
    if (this.loading) return m('div.container', [m('h2', '维修列表'), m('p', '加载中…')]);
    if (this.error) return m('div.container', [m('h2', '维修列表'), m('div.Alert.Alert--error', this.error)]);

    const scopeNote = this.meta && this.meta.scope === 'all' ? '全部维修单（物业 / 管理员视角）' : '我的维修单';
    const options = (this.meta && this.meta.status_options) || STATUS_KEYS.map((s) => ({ status: s, name: STATUS_LABELS[s] }));
    const total = this.meta ? this.meta.total : this.items.length;
    const isHandler = this.meta && this.meta.scope === 'all';

    return m('div.container', [
      m('h2', '维修列表'),
      m('p', scopeNote),
      m('div', { style: CARD_STYLE }, [
        m('div', { style: 'display:flex; flex-wrap:wrap; gap:6px; margin-bottom:8px;' }, [
          m('button.Button', { disabled: this.status === '', onclick: () => { this.status = ''; this.page = 1; this.fetch(); } }, '全部'),
          ...options.map((o: any) =>
            m('button.Button', {
              disabled: this.status === o.status,
              onclick: () => { this.status = o.status; this.page = 1; this.fetch(); },
            }, o.name)
          ),
        ]),
        m('div.Form-group', [
          m('input.FormControl', {
            type: 'text', value: this.q, placeholder: '搜索标题关键词', style: INPUT_STYLE,
            oninput: (e: any) => { this.q = e.target.value; },
          }),
          m('button.Button', { style: 'margin-top:6px;', onclick: () => { this.page = 1; this.fetch(); } }, '搜索'),
        ]),
      ]),
      this.items.length === 0
        ? m('p', '暂无维修单。')
        : this.items.map((d: any) =>
            m('div', { style: CARD_STYLE }, [
              m('div', { style: 'font-weight:bold; font-size:16px;' }, [
                m('a', {
                  href: '/d/' + d.id,
                  onclick: (e: any) => { e.preventDefault(); m.route.set('/d/' + d.id); },
                }, d.title),
              ]),
              m('div', [
                d.status_label ? `状态：${d.status_label}` : '',
                d.category_label ? ` · 类别：${d.category_label}` : '',
                d.urgency_label ? ` · 紧急程度：${d.urgency_label}` : '',
                ` · ${d.username || ''} · ${d.comment_count} 回复`,
              ].join('')),
              d.residence
                ? m('div', `房屋：${d.residence.community}${d.residence.building}${d.residence.unit}${isHandler || String(d.user_id) === String((app as any).session.user && (app as any).session.user.id()) ? d.residence.room_no : ''}`)
                : null,
              d.contact ? m('div', `联系方式：${d.contact}`) : null,
              d.appointment_at ? m('div', `预约上门：${d.appointment_at}`) : null,
              d.created_at ? m('div', { style: 'opacity:0.7;' }, `申报时间：${d.created_at}`) : null,
            ])
          ),
      m('div', { style: 'margin-top:12px;' }, [
        m('span', `共 ${total} 条，第 ${this.page} 页`),
        m('button.Button', { style: 'margin-left:8px;', disabled: this.page <= 1, onclick: () => { this.page--; this.fetch(); } }, '上一页'),
        m('button.Button', { style: 'margin-left:6px;', disabled: this.items.length < 50, onclick: () => { this.page++; this.fetch(); } }, '下一页'),
      ]),
    ]);
  }
}

// NOTE: Flarum 2.x DefaultResolver only accepts Component subclasses
// (or lazy imports) as route components.
class RepairPage extends Component {
  loading: boolean = true;
  houses: any[] = [];
  title: string = '';
  content: string = '';
  category: string = 'other';
  urgency: string = 'normal';
  contact: string = '';
  appointment: string = '';
  houseId: string = '';
  includeHouse: boolean = true;
  submitting: boolean = false;
  error: string | null = null;

  oninit(vnode: any) {
    super.oninit(vnode);
    if (!(app as any).session.user) {
      this.loading = false;
      return;
    }
    (app as any).request({ method: 'GET', url: '/api/hooey/my-residences' }).then(
      (res: any) => {
        this.houses = res.data || [];
        if (this.houses.length === 1) this.houseId = String(this.houses[0].id);
        this.loading = false;
        m.redraw();
      },
      () => {
        this.houses = [];
        this.loading = false;
        m.redraw();
      }
    );
  }

  submit(e: any) {
    e.preventDefault();
    if (!this.title.trim() || !this.content.trim()) {
      this.error = '请填写标题和维修内容。';
      return;
    }
    this.submitting = true;
    this.error = null;
    (app as any).request({
      method: 'POST',
      url: '/api/hooey/repairs',
      body: {
        title: this.title.trim(),
        body: this.content.trim(),
        category: this.category,
        urgency: this.urgency,
        contact: this.contact.trim(),
        appointment_at: this.appointment || null,
        residence_id: this.houseId ? parseInt(this.houseId, 10) : null,
        include_house: this.includeHouse,
      },
    }).then(
      (res: any) => {
        const id = res.data && (res.data.discussion_id || res.data.id);
        m.route.set('/d/' + id);
      },
      (err: any) => {
        this.submitting = false;
        this.error = apiError(err, '提交失败，请检查权限后重试。');
        m.redraw();
      }
    );
  }

  view() {
    if (!(app as any).session.user) {
      return m('div.container', [m('h2', '维修申报'), m('p', '请先登录后申报维修。')]);
    }
    if (this.loading) return m('div.container', [m('h2', '维修申报'), m('p', '加载中…')]);

    const requireVerified = forumAttr('hooeyRepairRequireVerified') !== false;

    return m('div.container', [
      m('h2', '维修申报'),
      m('p', '提交后将在管家处版块生成维修帖，状态为待处理，物业会收到通知。联系方式、预约时间和精确房号只留给物业，不写进帖子正文。'),
      requireVerified && this.houses.length === 0
        ? m('div.Alert.Alert--error', '你还没有认证房屋。维修申报需先完成房屋认证；如为租户或代报，请联系物业或业委会。')
        : null,
      this.error ? m('div.Alert.Alert--error', this.error) : null,
      m('div', { style: CARD_STYLE }, [
        m('form', { onsubmit: (e: any) => this.submit(e) }, [
          m('div.Form-group', [
            m('label.label', '标题'),
            m('input.FormControl', {
              type: 'text', value: this.title, placeholder: '例如：厨房水管漏水', style: INPUT_STYLE,
              oninput: (e: any) => { this.title = e.target.value; },
            }),
          ]),
          m('div.Form-group', [
            m('label.label', '维修类别'),
            m('select.FormControl', {
              value: this.category, style: INPUT_STYLE,
              onchange: (e: any) => { this.category = e.target.value; },
            }, Object.keys(CATEGORIES).map((key) => m('option', { value: key }, CATEGORIES[key]))),
          ]),
          m('div.Form-group', [
            m('label.label', '紧急程度'),
            m('select.FormControl', {
              value: this.urgency, style: INPUT_STYLE,
              onchange: (e: any) => { this.urgency = e.target.value; },
            }, Object.keys(URGENCIES).map((key) => m('option', { value: key }, URGENCIES[key]))),
          ]),
          m('div.Form-group', [
            m('label.label', '维修内容'),
            m('textarea.FormControl', {
              value: this.content, placeholder: '请描述故障情况、位置等', rows: 5, style: INPUT_STYLE,
              oninput: (e: any) => { this.content = e.target.value; },
            }),
          ]),
          m('div.Form-group', [
            m('label.label', '房屋'),
            m('select.FormControl', {
              value: this.houseId, style: INPUT_STYLE,
              onchange: (e: any) => { this.houseId = e.target.value; },
            }, [
              m('option', { value: '' }, this.houses.length ? '不选择' : '暂无认证房屋'),
              ...this.houses.map((h: any) =>
                m('option', { value: String(h.id) }, `${h.community}${h.building}${h.unit}${h.room_no}`)
              ),
            ]),
          ]),
          this.houseId
            ? m('div.Form-group', [
                m('label', [
                  m('input', {
                    type: 'checkbox', checked: this.includeHouse,
                    onchange: (e: any) => { this.includeHouse = e.target.checked; },
                  }),
                  ' 在帖内显示栋/单元（不显示房号；房号只留给物业）',
                ]),
              ])
            : null,
          m('div.Form-group', [
            m('label.label', '联系方式（只留给物业）'),
            m('input.FormControl', {
              type: 'text', value: this.contact, placeholder: '手机号或微信', style: INPUT_STYLE,
              oninput: (e: any) => { this.contact = e.target.value; },
            }),
          ]),
          m('div.Form-group', [
            m('label.label', '预约上门时间（可选，只留给物业）'),
            m('input.FormControl', {
              type: 'datetime-local', value: this.appointment, style: INPUT_STYLE,
              oninput: (e: any) => { this.appointment = e.target.value; },
            }),
          ]),
          m('button.Button.Button--primary[type=submit]', { disabled: this.submitting }, this.submitting ? '提交中…' : '提交维修申报'),
        ]),
      ]),
    ]);
  }
}

class RepairCreatedNotification extends Notification {
  icon() {
    return 'fas fa-tools';
  }
  href() {
    const discussion = this.attrs.notification.subject();
    return discussion ? (app as any).route.discussion(discussion) : '/repairs';
  }
  content() {
    return (app as any).translator.trans('leungking-repair-form.forum.notifications.repair_created_text', {
      user: this.attrs.notification.fromUser(),
    });
  }
  excerpt() {
    const discussion = this.attrs.notification.subject();
    return discussion ? discussion.title() : '';
  }
}

class RepairStatusChangedNotification extends Notification {
  icon() {
    return 'fas fa-tools';
  }
  href() {
    const discussion = this.attrs.notification.subject();
    return discussion ? (app as any).route.discussion(discussion) : '/repairs';
  }
  content() {
    return (app as any).translator.trans('leungking-repair-form.forum.notifications.repair_status_changed_text', {
      user: this.attrs.notification.fromUser(),
    });
  }
  excerpt() {
    const content = this.attrs.notification.content() || {};
    const discussion = this.attrs.notification.subject();
    const title = discussion ? discussion.title() : '';
    return content.statusLabel ? `${title} · ${content.statusLabel}` : title;
  }
}

const repairStatusCache = new Map<string, string | null>();
const discussionTagCache = new Map<string, string[]>();
const discussionTagFetching = new Set<string>();
let repairStatusError: string | null = null;

(app as any).initializers.add('leungking-repair-form', () => {
  (app as any).routes['hooey.repair'] = { path: '/repair', component: RepairPage };
  (app as any).routes['hooey.repairs'] = { path: '/repairs', component: RepairsPage };

  try {
    (app as any).notificationComponents.repairCreated = RepairCreatedNotification;
    (app as any).notificationComponents.repairStatusChanged = RepairStatusChangedNotification;
    extend((NotificationGrid as any).prototype, 'notificationTypes', function (items: any) {
      items.add('repairCreated', {
        name: 'repairCreated',
        icon: 'fas fa-tools',
        label: (app as any).translator.trans('leungking-repair-form.forum.settings.notify_repair_created_label'),
      });
      items.add('repairStatusChanged', {
        name: 'repairStatusChanged',
        icon: 'fas fa-tools',
        label: (app as any).translator.trans('leungking-repair-form.forum.settings.notify_repair_status_changed_label'),
      });
    });
  } catch (e) {
    // Notification rendering is best-effort; alerts still stored.
  }

  // Status change on repair threads, handlers only, valid transitions
  // only. The author sees the status tag and follows up by replying.
  extend((DiscussionPage as any).prototype, 'sidebarItems', function (this: any, items: any) {
    try {
      const discussion = this.discussion;
      if (!discussion || !currentUserIsRepairHandler()) return;

      const discussionId = String(discussion.id());
      let tagIds: string[] = [];
      try {
        tagIds = (discussion.tags() || []).map((t: any) => String(t.id()));
      } catch (e) {
        tagIds = [];
      }
      if (!tagIds.length && discussionTagCache.has(discussionId)) {
        tagIds = discussionTagCache.get(discussionId) || [];
      }
      if (!tagIds.length) {
        if (!discussionTagFetching.has(discussionId)) {
          discussionTagFetching.add(discussionId);
          (app as any).request({ method: 'GET', url: '/api/discussions/' + discussionId }).then(
            (res: any) => {
              const linked = (res.data && res.data.relationships && res.data.relationships.tags && res.data.relationships.tags.data) || [];
              discussionTagCache.set(discussionId, linked.map((t: any) => String(t.id)));
              m.redraw();
            },
            () => {
              discussionTagFetching.delete(discussionId);
            }
          );
        }
        return;
      }

      const parentId = parentTagId();
      const isRepair = !!(parentId && tagIds.includes(parentId));
      if (!isRepair) return;

      // Structured status from hooey_repairs (status tags no longer exist).
      if (!repairStatusCache.has(discussionId)) {
        repairStatusCache.set(discussionId, null);
        (app as any).request({ method: 'GET', url: '/api/hooey/repairs?discussion_id=' + discussionId }).then(
          (res: any) => {
            const row = (res.data || [])[0];
            repairStatusCache.set(discussionId, row ? row.status : null);
            m.redraw();
          },
          () => {}
        );
      }
      const current = repairStatusCache.get(discussionId) || null;
      const next = current ? NEXT_STATUSES[current] : (['processing'] as RepairStatusKey[]);

      const changeStatus = async (status: RepairStatusKey) => {
        repairStatusError = null;
        // Flarum 2.1 themed confirm dialog; fall back if unavailable.
        let confirmed = true;
        if (typeof (app as any).confirm === 'function') {
          confirmed = await (app as any).confirm({
            message: `确定将维修状态改为「${STATUS_LABELS[status]}」吗？`,
            confirmText: '确定',
          });
        }
        if (!confirmed) return;
        (app as any).request({
          method: 'POST',
          url: '/api/hooey/repairs/' + discussionId + '/status',
          body: { status },
        }).then(
          () => {
            window.location.reload();
          },
          (err: any) => {
            repairStatusError = apiError(err, '改状态失败，请检查权限后重试。');
            m.redraw();
          }
        );
      };

      items.add(
        'repair-status',
        m('div', { style: 'margin:12px 0;' }, [
          m('div', { style: 'font-weight:bold; margin-bottom:6px;' }, '维修状态' + (current ? `：${STATUS_LABELS[current]}` : '')),
          repairStatusError ? m('div.Alert.Alert--error', repairStatusError) : null,
          m('div', next.map((status) =>
            m('button.Button', {
              style: 'margin-right:6px; margin-bottom:6px;',
              onclick: () => changeStatus(status),
            }, status === 'processing' && current === 'done' ? '重新打开（处理中）' : '改为' + STATUS_LABELS[status])
          )),
        ]),
        80
      );
    } catch (e) {
      // Never break the discussion page on a sidebar failure.
    }
  });
});
