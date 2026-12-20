from pathlib import Path
import os
import re
import shutil
import subprocess

from playwright.sync_api import sync_playwright

ROOT = Path(__file__).resolve().parents[2]
TEST_DIR = Path(__file__).resolve().parent
FIXTURES = TEST_DIR / ".artifacts" / "main"
CHROMIUM = os.environ.get("PLAYWRIGHT_CHROMIUM_EXECUTABLE") or shutil.which("chromium") or shutil.which("chromium-browser") or "/usr/bin/chromium"


def build_fixtures():
    subprocess.run(["php", str(TEST_DIR / "render_main_fixtures.php")], cwd=ROOT, check=True, capture_output=True, text=True)


def test_main_blade_markup_rendering_responsive_layout_and_controls():
    build_fixtures()
    expected = {
        "login": {"heading": "Portal Ujian & Administrasi Madrasah", "selector": "#loginForm", "controls": ["#identifier", "#password", "#submitBtn"]},
        "admin-dashboard": {"heading": "Dashboard Admin Madrasah", "selector": "main", "controls": ["a[href='/admin/users']", "a[href='/admin/academic']"]},
        "admin-users": {"heading": "Manajemen Pengguna & Akun", "selector": "main", "controls": ['button[wire\\:click="openCreateModal"]', 'input[wire\\:model\\.live="search"]']},
        "teacher-dashboard": {"heading": "Dashboard Guru", "selector": "main", "controls": ["a"]},
        "student-exams": {"heading": "Ujian Saya", "selector": "main", "controls": ["a", "button"]},
        "student-exam-runner": {"heading": "Jadwal mulai", "selector": "#exam-app", "controls": ["#start-button", "#previous-button", "#next-button", "#submit-button", "#question-nav-panel", "#mobile-sync-retry", "#answer-sync-progress", "#answer-sync-progress-bar"]},
    }
    errors = []
    with sync_playwright() as p:
        browser = p.chromium.launch(headless=True, executable_path=CHROMIUM, args=["--no-sandbox", "--disable-dev-shm-usage"])
        for name, contract in expected.items():
            page = browser.new_page(viewport={"width": 1365, "height": 900})
            page.on("pageerror", lambda error: errors.append(str(error)))
            page.set_content((FIXTURES / f"{name}.html").read_text(), wait_until="load")
            assert page.locator(contract["selector"]).count() >= 1, name
            assert contract["heading"].casefold() in page.locator("body").inner_text().casefold(), name
            for selector in contract["controls"]:
                assert page.locator(selector).count() >= 1, f"{name}: {selector}"
            desktop_overflow = page.evaluate("document.documentElement.scrollWidth > window.innerWidth")
            assert not desktop_overflow, f"{name}: horizontal overflow at desktop width"

            if name == "student-exam-runner":
                # Static fixtures preserve the runner's initial hidden state;
                # expose it to exercise the actual desktop hit-testing geometry.
                page.locator("#runner-panel").evaluate("(panel) => panel.classList.remove('hidden')")
                # Model the runner's desktop-open details state and verify that
                # the right-column navigation never intercepts answer input.
                page.locator("#question-nav-panel").evaluate("(panel) => panel.open = true")
                page.locator("#question-input").evaluate("""(root) => {
                    const label = document.createElement('label');
                    label.textContent = 'A';
                    label.style.display = 'block';
                    label.style.marginTop = '320px';
                    const input = document.createElement('input');
                    input.type = 'radio';
                    input.name = 'desktop-answer-regression';
                    input.value = 'A';
                    label.prepend(input);
                    root.append(label);
                }""")
                desktop_nav = page.locator("#question-nav-panel").evaluate("""(panel) => ({
                    position: getComputedStyle(panel).position,
                    gridColumn: getComputedStyle(panel).gridColumn,
                    backdrop: getComputedStyle(panel).backgroundColor,
                    toggleDisplay: getComputedStyle(panel.querySelector('.question-nav-toggle')).display,
                    parentClass: panel.parentElement.className,
                    actionbarContainsPanel: !!panel.closest('.exam-mobile-actionbar'),
                    workspaceDisplay: getComputedStyle(panel.parentElement).display,
                    workspace: panel.parentElement.getBoundingClientRect().toJSON(),
                    card: document.querySelector('.question-card').getBoundingClientRect().toJSON()
                })""")
                assert desktop_nav["position"] == "sticky", f"desktop navigation must remain a sidebar: {desktop_nav}"
                assert desktop_nav["gridColumn"] == "2", f"desktop navigation must occupy the right column: {desktop_nav}"
                assert desktop_nav["backdrop"] == "rgba(0, 0, 0, 0)", f"desktop navigation must not paint a full-screen backdrop: {desktop_nav}"
                assert desktop_nav["toggleDisplay"] == "none", f"desktop navigation toggle must not overlay the answer area: {desktop_nav}"
                assert desktop_nav["parentClass"] == "exam-workspace", f"desktop navigation must be a direct workspace child: {desktop_nav}"
                assert not desktop_nav["actionbarContainsPanel"], f"desktop navigation must not be nested in the mobile actionbar hit area: {desktop_nav}"
                assert desktop_nav["workspaceDisplay"] == "grid", f"desktop navigation must use the workspace grid directly: {desktop_nav}"
                assert desktop_nav["workspace"]["width"] > desktop_nav["card"]["width"], f"desktop workspace must reserve a right sidebar column: {desktop_nav}"
                # Reassert the desktop viewport after fixture hydration so the
                # breakpoint used by Chromium is deterministic, then place the
                # answer target in the unobstructed reading area before a real click.
                page.set_viewport_size({"width": 1365, "height": 900})
                page.wait_for_timeout(50)
                answer = page.locator("#question-input input[type=radio]")
                answer.scroll_into_view_if_needed()
                answer.evaluate("(input) => input.scrollIntoView({block: 'center', inline: 'nearest'})")
                answer.click()
                assert answer.is_checked(), "desktop answer option must receive mouse clicks"

                desktop_actions = page.locator(".exam-mobile-actionbar").evaluate("""(bar) => {
                    const previous = bar.querySelector("#previous-button").getBoundingClientRect();
                    const next = bar.querySelector("#next-button").getBoundingClientRect();
                    const style = getComputedStyle(bar);
                    return {
                        display: style.display,
                        columns: style.gridTemplateColumns,
                        previous: {left: previous.left, top: previous.top, bottom: previous.bottom},
                        next: {left: next.left, top: next.top, bottom: next.bottom},
                        bar: bar.getBoundingClientRect().toJSON(),
                        paddingBottom: parseFloat(style.paddingBottom)
                    };
                }""")
                assert desktop_actions["display"] == "grid", f"desktop actions must be a dedicated grid row: {desktop_actions}"
                assert abs(desktop_actions["previous"]["top"] - desktop_actions["next"]["top"]) <= 1, f"desktop previous/next controls must share one horizontal row: {desktop_actions}"
                assert desktop_actions["previous"]["left"] < desktop_actions["next"]["left"], f"desktop previous/next controls must be side by side: {desktop_actions}"
                assert desktop_actions["paddingBottom"] >= 32, f"desktop action row must keep generous lower breathing room: {desktop_actions}"

                runner_source = (ROOT / "resources/views/student/exams/show.blade.php").read_text()
                inline_media_helper = re.search(r"    function collectInlineQuestionImageIds\([\s\S]*?\n    \}", runner_source).group(0)
                inline_media_result = page.evaluate("""(helperSource) => {
                    const collect = new Function(helperSource + '; return collectInlineQuestionImageIds;')();
                    const mediaId = '123e4567-e89b-42d3-a456-426614174000';
                    const mediaUrl = '/media/question-image';
                    return {
                        html: collect('<p>Soal</p><img src="' + mediaUrl + '">', [{id: mediaId, url: mediaUrl}], []),
                        structured: collect('', [{id: mediaId}], [{runs: [{type: 'image', media_id: mediaId}]}])
                    };
                }""", inline_media_helper)
                assert inline_media_result["html"] == ["123e4567-e89b-42d3-a456-426614174000"], f"HTML image URL must map to its snapshot media ID: {inline_media_result}"
                assert inline_media_result["structured"] == ["123e4567-e89b-42d3-a456-426614174000"], f"structured inline image must be excluded from the separate media block: {inline_media_result}"
                reconnect_card_class = page.locator("#reconnect-gate > div").get_attribute("class")
                assert "mb-44" in reconnect_card_class, f"reconnect card must clear the fixed footer: {reconnect_card_class}"
                assert "if (mutating && deliveryMode === 'SEMI_ONLINE')" in runner_source
                assert "if (![401, 419].includes(response.status) && !fenceMismatch) break;" in runner_source
                assert "for (let recoveryAttempt = 0; recoveryAttempt < 3" in runner_source
                assert "const recovered = await refreshCsrfCookie()" in runner_source
                assert "document.querySelector('meta[name=\"csrf-token\"]')?.setAttribute('content', csrf)" in runner_source
                assert "refreshSameDeviceSession()" in runner_source
                assert "await submitExam(true, true)" in runner_source
                assert "overscroll-behavior-y: none" in runner_source
                offline_lock_css = re.search(r"html\.exam-offline-lock\s*\{([^}]*)\}", runner_source).group(1)
                assert "overflow-y: auto !important" in offline_lock_css
                assert "overscroll-behavior-y: none !important" in offline_lock_css
                assert not re.search(r"overflow(?:-y)?\s*:\s*hidden|position\s*:\s*fixed", offline_lock_css)
                assert "navigator.serviceWorker.register(app.dataset.offlineWorkerUrl" in runner_source
                assert "fontScaleValues = { small: '0.9', normal: '1', large: '1.15' }" in runner_source
                assert "localStorage.setItem(fontScaleKey, selected)" in runner_source

                probe_function = re.search(r"    async function probeInternetConnectivity\([\s\S]*?\n    \}", runner_source).group(0)
                offline_status_function = re.search(r"    function setSemiOnlineOfflineStatus\(\)[\s\S]*?\n    \}", runner_source).group(0)
                refresh_function = re.search(r"    async function refreshConnectivityStatus\(\)[\s\S]*?\n    \}", runner_source).group(0)
                guard_function = re.search(r"    const syncPullToRefreshGuard = \(\) => \{[\s\S]*?\n    \};", runner_source).group(0)
                sanitizer_function = re.search(r"    function stripStudentAnswerKeyLines\([\s\S]*?\n    \}", runner_source).group(0)
                probe_contract = page.evaluate("""async ({probeSource, statusSource, refreshSource, guardSource, sanitizerSource}) => {
                    const harness = [
                        "const state = {networkOffline: false, connectivityProbeBusy: false, airplaneGateActive: false, attemptId: null, localDb: null, attemptLocked: false, attemptCompleted: false};",
                        "const deliveryMode = 'SEMI_ONLINE';",
                        "const el = (id) => document.getElementById(id);",
                        "const setSaveStatus = (message) => { el('save-status').textContent = message; };",
                        "const setRunnerLocked = () => {};",
                        "const updateStartConnectivity = () => {};"
                    ].join("\\n") + "\\n" + guardSource + "\\n" + probeSource + "\\n" + statusSource + "\\n" + refreshSource + "\\n" +
                    "const originalFetch = window.fetch; window.fetch = async () => { throw new TypeError('Failed to fetch'); }; " +
                    "return refreshConnectivityStatus().then(() => { window.fetch = originalFetch; const offlineWithoutAttempt = document.documentElement.classList.contains('exam-offline-lock'); state.attemptId = 'attempt-1'; syncPullToRefreshGuard(); const offlineWithAttempt = document.documentElement.classList.contains('exam-offline-lock'); state.networkOffline = false; syncPullToRefreshGuard(); const onlineAfterReconnect = document.documentElement.classList.contains('exam-offline-lock'); state.attemptCompleted = true; syncPullToRefreshGuard(); const afterFinalSubmit = document.documentElement.classList.contains('exam-offline-lock'); return {navigatorOnline:navigator.onLine, networkOffline:true, status:el('save-status').textContent, statusClass:el('save-status').className, offlineWithoutAttempt, offlineWithAttempt, onlineAfterReconnect, afterFinalSubmit}; });";
                    const runOfflineCheck = new Function('window', 'document', harness);
                    const offline = await runOfflineCheck(window, document);
                    const sanitize = new Function(sanitizerSource + '; return stripStudentAnswerKeyLines;')();
                    const sanitized = sanitize('<p>Pertanyaan siswa</p><p>KUNCI: B</p><p>Kunci Jawaban: opsi B</p>');
                    const stem = document.getElementById('question-stem');
                    stem.innerHTML = sanitized;
                    return {...offline, sanitized, renderedText: stem.textContent};
                }""", {
                    "probeSource": probe_function,
                    "statusSource": offline_status_function,
                    "refreshSource": refresh_function,
                    "guardSource": guard_function,
                    "sanitizerSource": sanitizer_function
                })
                assert probe_contract["navigatorOnline"] is True, f"test must reproduce navigator.onLine=true: {probe_contract}"
                assert probe_contract["networkOffline"] is True, f"failed probe must set offline state despite navigator.onLine=true: {probe_contract}"
                assert probe_contract["status"] == "Mode Pesawat / Offline aktif · Jawaban tersimpan di perangkat", f"offline badge must update immediately: {probe_contract}"
                assert "text-amber-800" in probe_contract["statusClass"], f"offline status must use amber styling: {probe_contract}"
                assert probe_contract["offlineWithoutAttempt"] is False, f"offline detail page without an active Attempt must retain native pull-to-refresh: {probe_contract}"
                assert probe_contract["offlineWithAttempt"] is True, f"offline active exam Attempt must lock pull-to-refresh: {probe_contract}"
                assert probe_contract["onlineAfterReconnect"] is True, f"active Attempt must retain the pull-to-refresh lock after reconnect: {probe_contract}"
                assert probe_contract["afterFinalSubmit"] is False, f"pull-to-refresh guard may release only after final submission: {probe_contract}"
                assert "Pertanyaan siswa" in probe_contract["renderedText"], f"question text must remain visible in the student question area: {probe_contract}"
                assert "KUNCI:" not in probe_contract["renderedText"] and "Kunci Jawaban:" not in probe_contract["renderedText"], f"answer key must not appear in the rendered student question area: {probe_contract}"

            if name in {"student-exams", "student-exam-runner"}:
                # Phone browsers can expose a 769px CSS viewport (tablet-like
                # width) despite a narrow physical screen / display scaling.
                page.set_viewport_size({"width": 769, "height": 900})
                page.wait_for_timeout(100)
                compact_metrics = page.evaluate("({width: innerWidth, scroll: document.documentElement.scrollWidth, left: document.querySelector('main').getBoundingClientRect().left, right: document.querySelector('main').getBoundingClientRect().right})")
                assert compact_metrics["scroll"] <= compact_metrics["width"] + 1, f"{name}: compact viewport overflow {compact_metrics}"
                assert compact_metrics["left"] >= -1 and compact_metrics["right"] <= compact_metrics["width"] + 1, f"{name}: content clipped at compact viewport {compact_metrics}"

            page.set_viewport_size({"width": 390, "height": 844})
            page.wait_for_timeout(100)
            if name == "student-exam-runner":
                # Reveal the phase-only controls to verify their responsive placement;
                # the pre-exam fixture correctly starts with them hidden.
                page.locator("#mobile-final-actions").evaluate("(element) => element.classList.remove('hidden')")
                assert page.locator("#next-button").is_visible(), "main mobile action must remain visible outside the navigation drawer"
                assert page.locator("#mobile-sync-retry").is_visible(), "mobile retry-sync action must be visible"
                progress_card = page.locator("#answer-sync-progress")
                progress_card.evaluate("(element) => element.classList.remove('hidden')")
                progress_card.locator("#answer-sync-progress-label").evaluate("(element) => element.textContent = 'Mengirim jawaban ke server: 4 / 50 soal tersinkron (31%)'")
                progress_card.locator("#answer-sync-progress-count").evaluate("(element) => element.textContent = '31%'")
                progress_bar = page.locator("#answer-sync-progress-bar")
                progress_bar.evaluate("(element) => { element.style.width = '31%'; element.setAttribute('aria-valuenow', '31'); }")
                assert progress_card.is_visible(), "answer sync progress card must be visible on mobile"
                assert "4 / 50" in progress_card.inner_text(), "progress must expose confirmed synced question count"
                assert progress_bar.get_attribute("aria-valuenow") == "31", "progress bar must expose its real percentage"
                page.set_viewport_size({"width": 1365, "height": 900})
                page.wait_for_timeout(100)
                assert page.locator("#next-button").is_visible(), "desktop primary action must remain visible"
                assert not page.locator("#mobile-sync-retry").is_visible(), "mobile-only retry control must not alter desktop UI"
                assert not progress_card.is_visible(), "sync progress card must not change the desktop layout"
                page.set_viewport_size({"width": 390, "height": 844})
                page.wait_for_timeout(100)
            if name == "student-exam-runner":
                # The production show.blade.php fixture is the real exam-detail
                # page in its Not started / pre-exam state. Exercise a long title
                # that previously forced the mobile topbar into a clipped layout.
                mobile_activity_title = page.locator(".student-exam-title-mobile")
                # Blade expressions are deliberately stripped when static fixtures
                # are rendered, so populate the dynamic text before checking layout
                # visibility (an empty inline span has no visible box in Chromium).
                mobile_activity_title.evaluate(
                    "(title) => { title.textContent = 'Asesmen Harian / Sumatif Lingkup Materi'; }"
                )
                assert mobile_activity_title.is_visible(), "mobile header must show the activity name"
                assert mobile_activity_title.inner_text() == "Asesmen Harian / Sumatif Lingkup Materi"
                mobile_activity_title.evaluate(
                    "(title) => { title.textContent = 'Kegiatan Khusus Guru - Input Manual'; }"
                )
                assert mobile_activity_title.inner_text() == "Kegiatan Khusus Guru - Input Manual", "manual activity name must be shown verbatim"
                mobile_activity_title.evaluate(
                    "(title) => { title.textContent = 'Asesmen Harian / Sumatif Lingkup Materi Ilmu Pengetahuan Alam dan Sosial - Kelas 6-A'; }"
                )
                page.locator(".student-exam-summary").evaluate(
                    "(summary) => { summary.lastElementChild.querySelector('dd').textContent = 'Not started'; }"
                )
                assert "Not started" in page.locator(".student-exam-summary").inner_text()
                assert page.locator("#instruction-panel").is_visible()
                assert "Jadwal mulai reguler" in page.locator("body").inner_text()
                assert "Peserta:" in page.locator("body").inner_text()
                mobile_header = page.locator(".student-exam-page .student-topbar-inner").evaluate("""(header) => {
                    const title = header.querySelector("h1");
                    const titleBlock = title.parentElement;
                    const button = header.querySelector("a");
                    const pageHeader = header.closest("header");
                    const headerStyle = getComputedStyle(header);
                    const titleStyle = getComputedStyle(title);
                    const buttonStyle = getComputedStyle(button);
                    return {
                        paddingTop: headerStyle.paddingTop,
                        paddingRight: headerStyle.paddingRight,
                        paddingBottom: headerStyle.paddingBottom,
                        paddingLeft: headerStyle.paddingLeft,
                        titleWhiteSpace: titleStyle.whiteSpace,
                        titleOverflow: titleStyle.textOverflow,
                        buttonFlexShrink: buttonStyle.flexShrink,
                        headerDisplay: headerStyle.display,
                        headerFlexWrap: headerStyle.flexWrap,
                        headerMaxWidth: headerStyle.maxWidth,
                        headerBoxSizing: headerStyle.boxSizing,
                        titleMinWidth: getComputedStyle(title.parentElement).minWidth,
                        titleFlex: getComputedStyle(title.parentElement).flex,
                        buttonWhiteSpace: buttonStyle.whiteSpace,
                        examAppPaddingBottom: getComputedStyle(document.querySelector('#exam-app')).paddingBottom,
                        header: pageHeader.getBoundingClientRect().toJSON(),
                        inner: header.getBoundingClientRect().toJSON(),
                        title: title.getBoundingClientRect().toJSON(),
                        titleBlock: titleBlock.getBoundingClientRect().toJSON(),
                        button: button.getBoundingClientRect().toJSON(),
                        headerScrollWidth: header.scrollWidth,
                        headerClientWidth: header.clientWidth,
                        documentScrollWidth: document.documentElement.scrollWidth,
                        documentClientWidth: document.documentElement.clientWidth,
                        viewport: document.querySelector('meta[name="viewport"]')?.content || null
                    };
                }""")
                assert mobile_header["paddingTop"] == "12px" and mobile_header["paddingBottom"] == "12px", f"mobile exam header must use compact py-3 padding: {mobile_header}"
                assert mobile_header["paddingLeft"] == "16px" and mobile_header["paddingRight"] == "16px", f"mobile exam header must use px-4 padding: {mobile_header}"
                assert mobile_header["titleWhiteSpace"] == "nowrap" and mobile_header["titleOverflow"] == "ellipsis", f"mobile exam title must stay on one truncated line: {mobile_header}"
                assert mobile_header["buttonFlexShrink"] == "0", f"Daftar Ujian button must not wrap below the title: {mobile_header}"
                assert mobile_header["headerDisplay"] == "flex" and mobile_header["headerFlexWrap"] == "nowrap", f"mobile header must be one horizontal flex row: {mobile_header}"
                assert mobile_header["inner"]["width"] <= mobile_header["documentClientWidth"] and mobile_header["headerBoxSizing"] == "border-box", f"mobile header must be viewport-bounded: {mobile_header}"
                assert float(mobile_header["titleMinWidth"].replace("px", "")) == 0 and mobile_header["titleFlex"].startswith("1 1"), f"mobile title block must shrink without pushing the button off-screen: {mobile_header}"
                assert mobile_header["buttonWhiteSpace"] == "nowrap", f"Daftar Ujian label must remain on one line: {mobile_header}"
                assert mobile_header["button"]["left"] >= mobile_header["header"]["left"], f"Daftar Ujian button must remain inside the header's left edge: {mobile_header}"
                assert mobile_header["header"]["left"] >= 0 and mobile_header["header"]["right"] <= 390, f"mobile header must stay within the 390px viewport: {mobile_header}"
                assert mobile_header["inner"]["left"] >= 0 and mobile_header["inner"]["right"] <= 390, f"mobile header content must stay within the 390px viewport: {mobile_header}"
                assert mobile_header["title"]["left"] >= 12, f"exam title must not be clipped at the left edge: {mobile_header}"
                assert mobile_header["button"]["right"] <= 378, f"Daftar Ujian button must stay inside the 12px right inset: {mobile_header}"
                assert abs((mobile_header["title"]["top"] + mobile_header["title"]["height"] / 2) - (mobile_header["button"]["top"] + mobile_header["button"]["height"] / 2)) < 8, f"Daftar Ujian and the long exam title must share one horizontal row: {mobile_header}"
                assert mobile_header["button"]["top"] <= mobile_header["title"]["bottom"] and mobile_header["title"]["top"] <= mobile_header["button"]["bottom"], f"Daftar Ujian must vertically align with the exam title: {mobile_header}"
                assert float(mobile_header["examAppPaddingBottom"].replace("px", "")) >= 176, f"mobile exam content needs 11rem of bottom clearance: {mobile_header}"
                assert mobile_header["viewport"] == "width=device-width, initial-scale=1.0, maximum-scale=5.0", f"exam briefing/runner must use the native mobile viewport: {mobile_header}"
                assert mobile_header["headerScrollWidth"] <= mobile_header["headerClientWidth"], f"mobile exam header must not overflow horizontally: {mobile_header}"
                assert mobile_header["documentScrollWidth"] <= mobile_header["documentClientWidth"], f"390px exam viewport must not overflow horizontally: {mobile_header}"
                page.set_viewport_size({"width": 1024, "height": 844})
                page.wait_for_timeout(50)
                desktop_exam_title = page.locator(".student-exam-title-desktop")
                # Static Blade fixtures strip PHP expressions from both title spans;
                # populate the desktop title before checking its rendered visibility.
                desktop_exam_title.evaluate(
                    "(title) => { title.textContent = 'Penilaian Sumatif Akhir Semester Matematika'; }"
                )
                assert desktop_exam_title.is_visible(), "desktop header must retain the full exam title"
                assert desktop_exam_title.inner_text() == "Penilaian Sumatif Akhir Semester Matematika"
                assert not page.locator(".student-exam-title-mobile").is_visible(), "activity-name replacement must be limited to mobile"
                page.set_viewport_size({"width": 390, "height": 844})
                page.wait_for_timeout(50)
            if name == "student-exam-runner":
                offline_scroll_contract = page.evaluate("""() => {
                    const root = document.documentElement;
                    const body = document.body;
                    const stem = document.querySelector("#question-stem");
                    for (let index = 0; index < 36; index += 1) {
                        const paragraph = document.createElement("p");
                        paragraph.textContent = "Konten soal panjang untuk pengujian scroll Mode Pesawat. ".repeat(4);
                        stem.appendChild(paragraph);
                    }
                    root.classList.add("exam-offline-lock");
                    body.classList.add("exam-offline-lock");
                    window.scrollTo(0, 0);
                    const style = getComputedStyle(root);
                    return {
                        maxScroll: Math.max(0, root.scrollHeight - window.innerHeight),
                        scrollingElement: document.scrollingElement?.tagName || null,
                        overflowY: style.overflowY,
                        bodyOverflowY: getComputedStyle(body).overflowY,
                        overscrollBehaviorY: style.overscrollBehaviorY,
                        bodyOverscrollBehaviorY: getComputedStyle(body).overscrollBehaviorY,
                        touchAction: style.touchAction,
                        bodyTouchAction: getComputedStyle(body).touchAction
                    };
                }""")
                assert offline_scroll_contract["maxScroll"] > 0, f"mobile exam fixture must include question content taller than 844px: {offline_scroll_contract}"
                question_stem = page.locator("#question-stem")
                question_stem.scroll_into_view_if_needed()
                stem_box = question_stem.bounding_box()
                assert stem_box is not None, "long question stem must be present for the offline scroll interaction"
                wheel_x = max(1, min(389, stem_box["x"] + min(stem_box["width"] / 2, 180)))
                wheel_y = max(1, min(843, stem_box["y"] + min(stem_box["height"] / 2, 180)))
                page.mouse.move(wheel_x, wheel_y)
                scroll_before_wheel = page.evaluate("window.scrollY")
                page.mouse.wheel(0, 700)
                page.wait_for_timeout(100)
                offline_scroll_contract["scrollBeforeWheel"] = scroll_before_wheel
                offline_scroll_contract["scrolledY"] = page.evaluate("window.scrollY")
                assert offline_scroll_contract["scrolledY"] > scroll_before_wheel, f"real mouse-wheel scrolling over long question content must advance the page while airplane mode is active: {offline_scroll_contract}"
                assert offline_scroll_contract["scrollingElement"] == "HTML", f"the document root must own viewport scrolling: {offline_scroll_contract}"
                assert offline_scroll_contract["overflowY"] == "auto" and offline_scroll_contract["bodyOverflowY"] == "visible", f"only the document root should own vertical scrolling so window.scrollY tracks native page movement: {offline_scroll_contract}"
                assert offline_scroll_contract["overscrollBehaviorY"] == "none" and offline_scroll_contract["bodyOverscrollBehaviorY"] == "none", f"offline lock must suppress browser pull-to-refresh without disabling scroll: {offline_scroll_contract}"
                assert offline_scroll_contract["touchAction"] == "pan-y" and offline_scroll_contract["bodyTouchAction"] == "pan-y", f"offline lock must explicitly preserve native vertical touch scrolling: {offline_scroll_contract}"
                assert "html.exam-offline-lock { overflow-y: auto !important; overscroll-behavior-y: none !important; touch-action: pan-y !important; }" in runner_source
                assert "body.exam-offline-lock { overflow-y: visible !important; overscroll-behavior-y: none !important; touch-action: pan-y !important; }" in runner_source
                assert "touch-action: pan-y !important" in offline_lock_css
                assert "touchmove" not in runner_source, "legacy touchmove interception must be absent"
                assert not re.search(r"(?:html|body)[^{]*\\{[^}]*touch-action\\s*:\\s*none|(?:html|body)[^{]*\\{[^}]*overflow(?:-y)?\\s*:\\s*hidden", runner_source, re.I)
                assert "if (deliveryMode === 'SEMI_ONLINE' && (!state.isReadyToSubmitPhase || state.networkOffline)) return;" in runner_source
                assert "if (deliveryMode === 'SEMI_ONLINE' && !state.isReadyToSubmitPhase) {" in runner_source

                gate_function = re.search(r"    function syncSemiOnlineConnectionGate\(\) \{[\s\S]*?\n    \}", runner_source).group(0)
                lock_function = re.search(r"    function setRunnerLocked\(locked\) \{[\s\S]*?\n    \}", runner_source).group(0)
                controls_function = re.search(r"    function updateSemiOnlinePhaseControls\(\) \{[\s\S]*?\n    \}", runner_source).group(0)
                phase_function = re.search(r"    function setReadyToSubmitPhase\(ready\) \{[\s\S]*?\n    \}", runner_source).group(0)
                gate_contract = page.evaluate("""({gateSource, lockSource, controlsSource, phaseSource}) => {
                    const state = {attemptId:"attempt-16",networkOffline:false,isReadyToSubmitPhase:false,readyPhaseSynced:false,airplaneGateActive:false,fenceBlocked:false,attemptLocked:false,questions:Array.from({length:49},(_,i)=>({id:i})),current:48};
                    const deliveryMode = "SEMI_ONLINE";
                    const el = (id) => document.getElementById(id);
                    const refreshConnectivityStatus = () => Promise.resolve(true);
                    const run = new Function("state","deliveryMode","el","refreshConnectivityStatus",
                        lockSource + "\\n" + controlsSource + "\\n" + gateSource + "\\n" + phaseSource +
                        "; return {syncSemiOnlineConnectionGate,setReadyToSubmitPhase,updateSemiOnlinePhaseControls};");
                    const api = run(state,deliveryMode,el,refreshConnectivityStatus);
                    const runner = el("runner-panel"), gate = el("airplane-gate");
                    api.syncSemiOnlineConnectionGate();
                    const questionCard = runner.querySelector(".question-card");
                    const onlineWorkLocked = !runner.inert && questionCard.inert
                        && !gate.classList.contains("hidden")
                        && !el("airplane-gate-title").textContent.includes("Tahap Pengumpulan")
                        && getComputedStyle(el("question-input")).pointerEvents === "none"
                        && !el("question-nav-panel").inert;
                    state.networkOffline = true;
                    api.syncSemiOnlineConnectionGate();
                    const offlineWorkUnlocked = !runner.inert && gate.classList.contains("hidden");
                    state.networkOffline = false;
                    api.syncSemiOnlineConnectionGate();
                    const reconnectedWorkLocked = runner.querySelector(".question-card").inert && !gate.classList.contains("hidden");
                    state.networkOffline = true;
                    api.setReadyToSubmitPhase(true);
                    const finalOfflinePrompt = runner.querySelector(".question-card").inert && !gate.classList.contains("hidden")
                        && el("airplane-gate-message").textContent.includes("Matikan Mode Pesawat Sekarang")
                        && !el("airplane-gate-back").classList.contains("hidden");
                    state.networkOffline = false;
                    api.syncSemiOnlineConnectionGate();
                    const finalOnlineAwaitingSync = !runner.inert && gate.classList.contains("hidden")
                        && !el("semi-online-ready-banner").classList.contains("hidden")
                        && el("submit-button").disabled;
                    state.readyPhaseSynced = true;
                    api.updateSemiOnlinePhaseControls();
                    const finalSubmitEnabled = !el("submit-button").disabled;
                    api.setReadyToSubmitPhase(false);
                    const onlineGateRestored = !runner.inert && !gate.classList.contains("hidden")
                        && runner.querySelector(".question-card").inert && !el("question-nav-panel").inert;
                    state.networkOffline = true;
                    api.setReadyToSubmitPhase(false);
                    state.networkOffline = false;
                    api.syncSemiOnlineConnectionGate();
                    const panel = el("question-nav-panel");
                    panel.open = false;
                    const actionbar = runner.querySelector(".exam-mobile-actionbar");
                    const summary = panel.querySelector(".question-nav-toggle");
                    const gateRect = gate.getBoundingClientRect();
                    const summaryRect = summary.getBoundingClientRect();
                    const summaryHit = document.elementFromPoint(summaryRect.left + summaryRect.width / 2, summaryRect.top + summaryRect.height / 2);
                    const summaryClickableAboveGate = (summaryHit === summary || summary.contains(summaryHit))
                        && getComputedStyle(actionbar).zIndex === "150"
                        && getComputedStyle(panel).zIndex === "151"
                        && Number(getComputedStyle(panel).zIndex) > Number(getComputedStyle(gate).zIndex);
                    panel.open = true;
                    const readyButton = el("ready-submit-button");
                    const readyRect = readyButton.getBoundingClientRect();
                    const readyHit = document.elementFromPoint(readyRect.left + readyRect.width / 2, readyRect.top + readyRect.height / 2);
                    const readyVisibleOnLastQuestion = !readyButton.classList.contains("hidden");
                    const readyClickableAboveGate = (readyHit === readyButton || readyButton.contains(readyHit))
                        && readyVisibleOnLastQuestion;
                    readyButton.addEventListener("click", () => api.setReadyToSubmitPhase(true));
                    readyButton.click();
                    const readyClickReleasesGate = state.isReadyToSubmitPhase && gate.classList.contains("hidden")
                        && !runner.inert;
                    state.networkOffline = true;
                    state.isReadyToSubmitPhase = false;
                    state.airplaneGateActive = false;
                    api.syncSemiOnlineConnectionGate();
                    return {onlineWorkLocked,offlineWorkUnlocked,reconnectedWorkLocked,finalOfflinePrompt,finalOnlineAwaitingSync,finalSubmitEnabled,onlineGateRestored,summaryClickableAboveGate,readyVisibleOnLastQuestion,readyClickableAboveGate,readyClickReleasesGate};
                }""", {"gateSource":gate_function,"lockSource":lock_function,"controlsSource":controls_function,"phaseSource":phase_function})
                assert gate_contract["onlineWorkLocked"], f"online connection during exam must lock all question interactions: {gate_contract}"
                assert gate_contract["offlineWorkUnlocked"], f"airplane mode must unlock the current question: {gate_contract}"
                assert gate_contract["reconnectedWorkLocked"], f"mid-exam reconnection must relock the question area: {gate_contract}"
                assert gate_contract["finalOfflinePrompt"], f"final phase must instruct students to reconnect and offer return-to-work: {gate_contract}"
                assert gate_contract["finalOnlineAwaitingSync"], f"final phase should release online overlay but wait for verified sync: {gate_contract}"
                assert gate_contract["finalSubmitEnabled"], f"submit becomes enabled only after final sync: {gate_contract}"
                assert gate_contract["onlineGateRestored"], f"return-to-work must restore question-only online blocker: {gate_contract}"
                assert gate_contract["summaryClickableAboveGate"], f"question navigation must remain clickable above the online blocker: {gate_contract}"
                assert gate_contract["readyVisibleOnLastQuestion"], f"ready-to-submit action must appear on question N of N: {gate_contract}"
                assert gate_contract["readyClickableAboveGate"], f"ready-to-submit action must remain clickable above the online blocker: {gate_contract}"
                assert gate_contract["readyClickReleasesGate"], f"ready-to-submit click must immediately release the online blocker for final sync: {gate_contract}"

                option_strip = re.search(r"    function stripOptionLetterPrefix\(value\) \{[\s\S]*?\n    \}", runner_source).group(0)
                option_blocks_strip = re.search(r"    function stripOptionLetterPrefixFromBlocks\(blocks\) \{[\s\S]*?\n    \}", runner_source).group(0)
                option_contract = page.evaluate("""({stripSource, blocksSource}) => {
                    const strip = new Function(stripSource + "; return stripOptionLetterPrefix;")();
                    const stripBlocks = new Function(stripSource + "\\n" + blocksSource + "; return stripOptionLetterPrefixFromBlocks;")();
                    return {plain:strip("  D. mulut adalah organ..."),blocks:stripBlocks([{runs:[{type:"text",text:"A. teks pilihan"}]}])[0].runs[0].text};
                }""", {"stripSource":option_strip,"blocksSource":option_blocks_strip})
                assert option_contract["plain"] == "mulut adalah organ...", f"plain option prefix should be removed: {option_contract}"
                assert option_contract["blocks"] == "teks pilihan", f"DOCX rich option prefix should be removed: {option_contract}"

                mobile_drawer = page.locator("#question-nav-panel")
                mobile_drawer.evaluate("(panel) => panel.open = true")
                drawer_style = mobile_drawer.evaluate("""(panel) => ({
                    position: getComputedStyle(panel).position,
                    zIndex: getComputedStyle(panel).zIndex,
                    closeVisible: getComputedStyle(panel.querySelector('#question-nav-close')).display !== 'none',
                    toggleHidden: getComputedStyle(panel.querySelector('.question-nav-toggle')).display === 'none'
                })""")
                assert drawer_style["position"] == "fixed", f"mobile navigation must use the modal drawer: {drawer_style}"
                assert drawer_style["zIndex"] == "152", f"mobile drawer must layer above the internet gate: {drawer_style}"
                assert drawer_style["closeVisible"], "mobile drawer close control must remain visible"
                assert drawer_style["toggleHidden"], "mobile drawer summary must be hidden while open"
                # Close the mobile drawer, then verify the answer card receives taps.
                mobile_drawer.evaluate("(panel) => panel.open = false")
                mobile_answer = page.locator("#question-input input[type=radio]")
                # Put the answer target in the unobstructed reading area; the
                # sticky mobile action bar intentionally occupies the bottom edge.
                mobile_answer.scroll_into_view_if_needed()
                mobile_answer.evaluate("(input) => input.scrollIntoView({block: 'center', inline: 'nearest'})")
                mobile_answer.click()
                assert mobile_answer.is_checked(), "mobile answer option must receive taps"
            mobile_metrics = page.evaluate("({width: innerWidth, scroll: document.documentElement.scrollWidth, body: document.body.scrollWidth})")
            if name in {"login", "student-exams", "student-exam-runner"}:
                assert mobile_metrics["scroll"] <= mobile_metrics["width"] + 1, f"{name}: mobile overflow {mobile_metrics}"
            if name == "student-exams":
                assert page.locator(".student-stat-card").count() == 3
                assert page.locator(".student-exam-card").count() >= 1
            else:
                # The ZIP has no built Vite/Tailwind asset; dashboard fixtures retain
                # source utility classes but cannot faithfully render their final CSS.
                source_name = "admin/user-management.blade.php" if name == "admin-users" else ("admin/dashboard.blade.php" if name == "admin-dashboard" else "teacher/portal-dashboard.blade.php")
                source = (ROOT / "resources/views/livewire" / source_name).read_text()
                assert "md:" in source or "sm:" in source, f"{name}: no responsive utility classes in Blade source"
            assert page.locator("input, button, select, textarea, a").count() > 0, f"{name}: no interactive HTML controls"
            page.close()
        browser.close()
    assert not errors, "Browser JavaScript errors: " + " | ".join(errors)


def test_question_bank_editor_toolbar_clicks_work_after_dynamic_modal_insertion():
    source = (ROOT / "resources/views/livewire/admin/question-bank.blade.php").read_text()
    script_match = re.search(r"@script\s*<script>([\s\S]*?)</script>\s*@endscript", source)
    assert script_match, "QuestionBank Livewire editor script must be present"
    script = script_match.group(1).replace(
        "const host = $wire.$el;",
        "const host = document.querySelector('[data-livewire-host]');",
    )
    assert "const host = document.querySelector('[data-livewire-host]');" in script

    markup = """
    <div data-question-editor data-upload-url="/fake-question-media">
      <div role="toolbar" class="flex flex-wrap items-center gap-1.5 w-full">
        <button type="button" data-editor-command="bold">B</button>
        <button type="button" data-editor-command="italic">I</button>
        <button type="button" data-editor-command="underline">U</button>
        <button type="button" data-editor-command="strikeThrough">S</button>
        <button type="button" data-editor-command="justifyLeft">Rata kiri</button>
        <button type="button" data-editor-command="justifyCenter">Tengah</button>
        <button type="button" data-editor-command="justifyRight">Rata kanan</button>
        <button type="button" data-editor-command="insertUnorderedList">Daftar</button>
        <button type="button" data-editor-command="insertOrderedList">1. Daftar</button>
        <button type="button" data-editor-direction="rtl">RTL Arab</button>
        <button type="button" data-math-open="stem">fx Rumus</button>
        <button type="button" data-editor-insert-table>Tabel 2x2</button>
        <button type="button" data-editor-insert-image>Insert Gambar</button>
        <input type="file" data-editor-image-input accept="image/jpeg,image/png,image/webp">
      </div>
      <section data-math-panel hidden>
        <div data-math-tabs></div><div data-math-palette></div>
        <input data-math-input>
        <div data-math-preview></div>
        <button type="button" data-math-insert>Sisipkan</button>
        <button type="button" data-math-close>Tutup</button>
      </section>
      <div data-editor-content contenteditable="true"><p>Soal awal</p></div>
      <textarea data-editor-stem-sync></textarea>
      <span data-editor-status></span>
    </div>
    """

    with sync_playwright() as p:
        browser = p.chromium.launch(headless=True, executable_path=CHROMIUM, args=["--no-sandbox", "--disable-dev-shm-usage"])
        page = browser.new_page()
        page.set_content("<meta name='csrf-token' content='test-token'><div data-livewire-host></div>")
        page.evaluate("""() => {
            window.fetch = async () => ({
                ok: true, status: 200,
                json: async () => ({success: true, data: {id: '123e4567-e89b-42d3-a456-426614174000'}})
            });
        }""")
        page.add_script_tag(content=script)
        page.locator("[data-livewire-host]").evaluate("(host, html) => host.innerHTML = html", markup)
        page.wait_for_function("document.querySelector('[data-livewire-host]')?.dataset.questionBankEditorEventsBound === '1'")

        page.evaluate("""() => {
            const paragraph = document.querySelector('[data-editor-content] p');
            const range = document.createRange();
            range.selectNodeContents(paragraph);
            const selection = window.getSelection();
            selection.removeAllRanges();
            selection.addRange(range);
        }""")
        page.locator('[data-editor-command="bold"]').click()
        assert page.locator("[data-editor-content] strong, [data-editor-content] b").count() == 1

        page.get_by_role("button", name="RTL Arab").click()
        assert page.locator("[data-editor-content] [data-editor-rtl-wrapper][dir='rtl']").count() == 1
        assert 'dir="rtl"' in page.locator("[data-editor-stem-sync]").input_value()

        page.get_by_role("button", name="Tabel 2x2").click()
        assert page.locator("[data-editor-content] table tr").count() == 2
        assert page.locator("[data-editor-content] table td").count() == 4
        assert "<table" in page.locator("[data-editor-stem-sync]").input_value()

        page.get_by_role("button", name="fx Rumus").click()
        assert page.locator("[data-math-panel]").is_visible()
        page.locator("[data-math-input]").fill("x^{2}+y_{1}")
        page.get_by_role("button", name="Sisipkan").click()
        assert page.locator("[data-editor-content] sup").count() >= 1
        assert page.locator("[data-editor-content] sub").count() >= 1
        assert "<sup>2</sup>" in page.locator("[data-editor-stem-sync]").input_value()

        with page.expect_file_chooser() as chooser_info:
            page.get_by_role("button", name="Insert Gambar").click()
        chooser_info.value.set_files({
            "name": "question.png",
            "mimeType": "image/png",
            "buffer": b"\x89PNG\r\n\x1a\n",
        })
        page.wait_for_selector("[data-editor-content] img[data-media-id='123e4567-e89b-42d3-a456-426614174000']")
        assert "123e4567-e89b-42d3-a456-426614174000" in page.locator("[data-editor-stem-sync]").input_value()
        assert "Gambar berhasil dipasang" in page.locator("[data-editor-status]").inner_text()
        browser.close()

def test_question_bank_card_actions_do_not_submit_form_or_raise_browser_errors():
    source = (ROOT / "resources/views/livewire/admin/question-bank.blade.php").read_text()
    for action in ("publishQuestion", "copyQuestion", "openEditModal", "confirmDeleteQuestion"):
        assert re.search(
            rf'<button type="button" wire:click="{action}\(',
            source,
        ), f"{action} must be a non-submit Livewire action button"

    errors = []
    with sync_playwright() as p:
        browser = p.chromium.launch(headless=True, executable_path=CHROMIUM, args=["--no-sandbox", "--disable-dev-shm-usage"])
        page = browser.new_page()
        page.on("pageerror", lambda error: errors.append(str(error)))
        page.set_content("""
            <form id="question-actions">
              <button type="button" wire:click="publishQuestion('q1')">Publikasikan</button>
              <button type="button" wire:click="copyQuestion('q1')">Salin Soal</button>
              <button type="button" wire:click="openEditModal('q1')">Edit</button>
              <button type="button" wire:click="confirmDeleteQuestion('q1')">Arsipkan</button>
            </form>
        """)
        page.evaluate("""
            () => {
              window.questionFormSubmits = 0;
              document.querySelector('form').addEventListener('submit', event => {
                event.preventDefault();
                window.questionFormSubmits += 1;
              });
            }
        """)
        for label in ("Publikasikan", "Salin Soal", "Edit", "Arsipkan"):
            page.get_by_role("button", name=label).click()
        assert page.evaluate("window.questionFormSubmits") == 0
        assert not errors, "Browser JavaScript errors: " + " | ".join(errors)
        browser.close()



def test_question_bank_math_overlay_uses_real_hidden_markup_without_intercepting_card_clicks():
    source = (ROOT / "resources/views/livewire/admin/question-bank.blade.php").read_text()
    panel_match = re.search(r'<section data-math-panel[^>]*>', source)
    assert panel_match, "the production question editor must expose its math overlay"
    panel_tag = panel_match.group(0)
    assert 'style="display: none;"' in panel_tag
    assert not re.search(r'\shidden(?:\s|=|>)', panel_tag.split("class=", 1)[0]), "the overlay must use one explicit visibility mechanism"
    assert 'wire:key="question-card-{{ $q->id }}-{{ $q->updated_at?->timestamp ?? 0 }}"' in source
    assert 'wire:key="question-editor-modal-{{ $editingQuestionId ?: \'new\' }}"' in source

    errors = []
    with sync_playwright() as p:
        browser = p.chromium.launch(headless=True, executable_path=CHROMIUM, args=["--no-sandbox", "--disable-dev-shm-usage"])
        page = browser.new_page(viewport={"width": 900, "height": 700})
        page.on("pageerror", lambda error: errors.append(str(error)))
        page.set_content(f"""
            <style>
                .fixed {{ position: fixed; inset: 0; }}
                .flex {{ display: flex; }}
                [class*="z-[70]"] {{ z-index: 70; }}
                #question-card-action {{ position: absolute; left: 120px; top: 120px; z-index: 1; }}
            </style>
            <button id="question-card-action" type="button">Edit</button>
            {panel_tag}
                <div>Editor Rumus</div>
            </section>
        """)
        panel = page.locator("[data-math-panel]")
        action = page.locator("#question-card-action")
        assert panel.evaluate("(element) => getComputedStyle(element).display") == "none"
        assert page.evaluate("""() => {
            const target = document.querySelector('#question-card-action');
            const rect = target.getBoundingClientRect();
            return document.elementFromPoint(rect.left + rect.width / 2, rect.top + rect.height / 2) === target;
        }"""), "closed math overlay must not intercept the card action"

        panel.evaluate("(element) => { element.style.display = 'flex'; element.setAttribute('aria-hidden', 'false'); }")
        assert panel.evaluate("(element) => getComputedStyle(element).display") == "flex"
        assert panel.evaluate("(element) => element.contains(document.elementFromPoint(150, 130))"), "open math overlay must receive hit-testing"

        panel.evaluate("(element) => { element.style.display = 'none'; element.setAttribute('aria-hidden', 'true'); }")
        assert page.evaluate("""() => {
            const target = document.querySelector('#question-card-action');
            const rect = target.getBoundingClientRect();
            return document.elementFromPoint(rect.left + rect.width / 2, rect.top + rect.height / 2) === target;
        }"""), "closing math overlay must restore card hit-testing"
        browser.close()

    assert not errors, "Browser JavaScript errors: " + " | ".join(errors)
