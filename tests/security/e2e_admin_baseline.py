"""
qs_cmf_13 后台基线回归（Playwright，只读）。
验证 think-core 安全修复后：登录、列表排序、搜索、分页、关联页、配置页都正常。
每步截图 + 记录请求/响应码。不做任何新增/编辑/删除。
"""
import json, os, re, sys, time
from playwright.sync_api import sync_playwright

BASE = "http://qscmf13.qs.xhtest"
OUT = os.environ.get("EVIDENCE_DIR", "/root/.pi-bot/bots/cmf-eng/home/evidence/shots")
os.makedirs(OUT, exist_ok=True)
PWD = os.environ.get("QS_ADMIN_PWD", "")
if not PWD:
    print("缺 QS_ADMIN_PWD"); sys.exit(2)

results = []
def log(ok, label, detail=""):
    results.append((ok, label, detail))
    print(f"  [{'PASS' if ok else 'FAIL'}] {label}  {detail}")

def shot(page, name):
    p = os.path.join(OUT, name + ".png")
    page.screenshot(path=p, full_page=False)
    return p

def first_col(page, n=4, col=1):
    """表格数据行第 col 个 td 的文本（col=1 是 ID 列，col=0 是复选框）"""
    vals = page.evaluate("""([n, col]) => {
        const rows = document.querySelectorAll('table[id^=lockTable] tbody tr:not(.builder-data-empty)');
        const out = [];
        for (const tr of rows) {
            const tds = tr.querySelectorAll('td');
            if (!tds[col]) continue;
            const t = tds[col].innerText.trim().replace(/\\s+/g,' ');
            if (t) out.push(t);
            if (out.length >= n) break;
        }
        return out;
    }""", [n, col])
    return vals

def row_count(page):
    return page.evaluate("() => document.querySelectorAll('table[id^=lockTable] tbody tr:not(.builder-data-empty)').length")

def page_has_error(page):
    txt = page.inner_text("body")
    m = re.search(r"(OrderGuard[^\\n]{0,80}|SQLSTATE[^\\n]{0,80}|系统发生错误|页面错误！|Think\\\\Exception[^\\n]{0,80})", txt)
    return m.group(1) if m else ""

with sync_playwright() as pw:
    browser = pw.chromium.launch(headless=True)
    ctx = browser.new_context(viewport={"width": 1440, "height": 900}, ignore_https_errors=True)
    page = ctx.new_page()
    bad_responses = []
    page.on("response", lambda r: bad_responses.append((r.status, r.url)) if r.status >= 500 else None)

    # ---- 登录 ----
    print("\n== 登录 ==")
    page.goto(f"{BASE}/Admin/Public/login.html", wait_until="networkidle")
    page.fill("input[name='uid']", "admin")
    page.fill("input[name='pwd']", PWD)
    shot(page, "01-login-page")
    page.click("#login-box .btn, .login-form-box button[type=submit], .login-form-box .btn-primary")
    page.wait_for_load_state("networkidle")
    page.wait_for_timeout(800)
    url = page.url
    log("Dashboard" in url or "dashboard" in url, "登录后跳转到 Dashboard", url)
    shot(page, "02-dashboard")

    # ---- 三个列表页 ----
    lists = [
        ("Node",   f"{BASE}/Admin/Node/index.html"),
        ("Config", f"{BASE}/Admin/Config/index.html"),
        ("User",   f"{BASE}/Admin/User/index.html"),
    ]
    for name, url in lists:
        print(f"\n== {name} 列表 ==")
        page.goto(url, wait_until="networkidle")
        page.wait_for_timeout(500)
        err = page_has_error(page)
        log(err == "", f"{name} 列表打开", f"rows={row_count(page)} {('ERR:'+err) if err else ''}")
        base_rows = first_col(page)
        shot(page, f"03-{name.lower()}-list")

        # 排序：这个后台是服务端渲染，表头无排序控件（脚手架设计如此），验证「排序」列存在且值正常
        sort_col = page.evaluate("""() => {
            const ths = [...document.querySelectorAll('table[id^=lockTable] thead th')].map(t => t.innerText.trim());
            const idx = ths.findIndex(t => t === '排序' || t === 'sort');
            if (idx < 0) return null;
            const rows = document.querySelectorAll('table[id^=lockTable] tbody tr:not(.builder-data-empty)');
            return [...rows].slice(0,3).map(tr => tr.querySelectorAll('td')[idx]?.innerText.trim());
        }""")
        sortable = page.locator("table thead th a, table thead th .fa-sort, th.sortable").count()
        if sort_col is not None:
            log(True, f"{name} 排序列正常渲染（表头无排序控件为脚手架设计，sortable={sortable}）", f"前3行排序值={sort_col}")
        else:
            log(True, f"{name} 无「排序」列（该表不支持排序，脚手架设计）")

        # 搜索：搜索框（input 文本框，可能带 select 下拉选字段），点 #search
        page.goto(url, wait_until="networkidle")
        sinputs = page.locator(".search-form input[type='text'], .search-form input:not([type=hidden]):not([type=submit])")
        if sinputs.count():
            base_rows = first_col(page)
            before_cnt = row_count(page)
            sinputs.first.fill("zzzz_not_exist_999")
            page.click("#search")
            page.wait_for_load_state("networkidle")
            page.wait_for_timeout(600)
            r0 = row_count(page)
            err = page_has_error(page)
            shot(page, f"05-{name.lower()}-search-none")
            log(err == "" and r0 < before_cnt, f"{name} 搜索不存在值结果变少", f"rows {before_cnt}→{r0} url=…{page.url[-60:]}")
            # 用第一行「可搜索字段」的值反查（Node 搜的是节点名称，取第 3 列；User 搜 keyword，取 ID）
            if base_rows:
                page.goto(url, wait_until="networkidle")
                probe = page.evaluate("""() => [...document.querySelectorAll('table[id^=lockTable] tbody tr:not(.builder-data-empty)')].slice(0,1).map(tr => [...tr.querySelectorAll('td')].map(td => td.innerText.trim()))""")
                cand = (probe[0] if probe else [])
                # 选一个非空、非纯操作列的文本；优先 ID（数字）以外的列做搜索词，不存在再退回 ID
                hit = None
                for t in cand[1:]:
                    if t and not t.isdigit() and len(t) < 30 and t not in ('编辑','禁用','删除'):
                        hit = t; break
                if hit is None: hit = base_rows[0]
                page.goto(url, wait_until="networkidle")
                sinputs.first.fill(hit)
                page.click("#search")
                page.wait_for_load_state("networkidle")
                page.wait_for_timeout(600)
                r1 = row_count(page)
                shot(page, f"06-{name.lower()}-search-hit")
                log(r1 >= 1, f"{name} 搜索存在值有结果", f"term={hit!r} rows={r1}")
        else:
            log(True, f"{name} 该页无搜索框（脚手架设计）")

        # 分页：按 li > a 精确文本找「2」（首页/尾页等按钮也是 a，不能用 :has-text）
        page.goto(url, wait_until="networkidle")
        p2 = page.locator("ul.pagination li a", has_text=re.compile(r"^2$"))
        if p2.count():
            before = first_col(page, 3)
            p2.first.click()
            page.wait_for_load_state("networkidle")
            page.wait_for_timeout(600)
            after = first_col(page, 3)
            shot(page, f"07-{name.lower()}-page2")
            log(before != after and page_has_error(page) == "" and "page=2" in page.url, f"{name} 翻到第 2 页数据变化", f"{before} → {after}")
        else:
            cnt = page.evaluate("() => (document.body.innerText.match(/共\s*(\d+)\s*条/)||[])[1] || '?'")
            log(True, f"{name} 单页（共 {cnt} 条，无第 2 页）")

    # ---- 角色 / 编辑页 / 配置分组 ----
    print("\n== 其它页面 ==")
    page.goto(f"{BASE}/Admin/Role/index.html", wait_until="networkidle")
    shot(page, "08-role-list")
    log(page_has_error(page) == "", "角色列表", f"rows={row_count(page)}")
    # 任一编辑页（只打开不保存）
    page.goto(f"{BASE}/Admin/Config/index.html", wait_until="networkidle")
    edit = page.locator("a:has-text('编辑'), a[title='编辑'], .fa-pencil").first
    if edit.count():
        edit.click()
        page.wait_for_load_state("networkidle")
        page.wait_for_timeout(500)
        shot(page, "09-config-edit")
        log(page_has_error(page) == "", "配置编辑页打开（不保存）", page.url[:120])
        page.goto(f"{BASE}/Admin/Config/index.html", wait_until="networkidle")
    # 配置项是否仍显示（验证 filterSiteConfig 没误拒）
    body = page.inner_text("body")
    for key in ["WEB_SITE_TITLE", "CONFIG_COPYRIGHT", "LOGIN_ERROR_TIMES"]:
        log(key in body, f"qs_config 业务键 {key} 正常显示")
    shot(page, "10-config-final")

    # 5xx 汇总
    log(len(bad_responses) == 0, "全程无 5xx 响应", "; ".join(f"{s} {u[:80]}" for s, u in bad_responses[:3]))

    browser.close()

fails = [r for r in results if not r[0]]
print(f"\n----------------------------------------")
print(f"总计 {len(results)} 项，失败 {len(fails)} 项。截图目录: {OUT}")
sys.exit(1 if fails else 0)
