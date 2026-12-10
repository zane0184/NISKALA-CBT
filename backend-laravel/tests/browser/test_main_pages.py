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
        "student-exam-runner": {"heading": "Jadwal mulai", "selector": "#exam-app", "controls": ["#start-button", "#previous-button", "#next-button", "#submit-button", "#question-nav-panel"]},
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
                assert "(response.status === 401 || response.status === 419) && mutating && deliveryMode === 'SEMI_ONLINE'" in runner_source
                assert "refreshSameDeviceSession()" in runner_source
                assert "await submitExam(true, true)" in runner_source
                assert "overscroll-behavior-y: none" in runner_source
                offline_lock_css = re.search(r"html\.exam-offline-lock,\s*body\.exam-offline-lock\s*\{([^}]*)\}", runner_source).group(1)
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
                        "const state = {networkOffline: false, connectivityProbeBusy: false, airplaneGateActive: false, attemptId: null, localDb: null, attemptLocked: false};",
                        "const deliveryMode = 'SEMI_ONLINE';",
                        "const el = (id) => document.getElementById(id);",
                        "const setSaveStatus = (message) => { el('save-status').textContent = message; };",
                        "const setRunnerLocked = () => {};",
                        "const updateStartConnectivity = () => {};"
                    ].join("\\n") + "\\n" + guardSource + "\\n" + probeSource + "\\n" + statusSource + "\\n" + refreshSource + "\\n" +
                    "const originalFetch = window.fetch; window.fetch = async () => { throw new TypeError('Failed to fetch'); }; " +
                    "return refreshConnectivityStatus().then(() => { window.fetch = originalFetch; const offlineWithoutAttempt = document.documentElement.classList.contains('exam-offline-lock'); state.attemptId = 'attempt-1'; syncPullToRefreshGuard(); const offlineWithAttempt = document.documentElement.classList.contains('exam-offline-lock'); state.networkOffline = false; syncPullToRefreshGuard(); const onlineAfterReconnect = document.documentElement.classList.contains('exam-offline-lock'); return {navigatorOnline:navigator.onLine, networkOffline:true, status:el('save-status').textContent, statusClass:el('save-status').className, offlineWithoutAttempt, offlineWithAttempt, onlineAfterReconnect}; });";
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
                assert probe_contract["onlineAfterReconnect"] is False, f"online reconnect must release the pull-to-refresh lock: {probe_contract}"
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
                scrollable_ancestor_guard = re.search(r"    const hasScrolledScrollableAncestor = target => \{[\s\S]*?\n    \};", runner_source).group(0)
                pull_guard_predicate = re.search(r"    const shouldBlockOfflinePullToRefresh = \(\{[\s\S]*?\n    \};", runner_source).group(0)
                offline_scroll_contract = page.evaluate("""({scrollableSource, predicateSource}) => {
                    const root = document.documentElement;
                    const body = document.body;
                    const shouldBlock = new Function(scrollableSource + "\\n" + predicateSource + "; return shouldBlockOfflinePullToRefresh;")();
                    root.classList.add("exam-offline-lock");
                    body.classList.add("exam-offline-lock");
                    window.scrollTo(0, 0);
                    const topY = window.scrollY;
                    const pullAtTopBlocked = shouldBlock({startX: 100, startY: 100, currentX: 100, currentY: 113, target: body});
                    const twelvePixelPullAllowed = !shouldBlock({startX: 100, startY: 100, currentX: 100, currentY: 112, target: body});
                    const swipeUpAtTopAllowed = !shouldBlock({startX: 100, startY: 120, currentX: 100, currentY: 100, target: body});
                    const maxScroll = Math.max(0, root.scrollHeight - window.innerHeight);
                    window.scrollTo(0, Math.min(140, maxScroll));
                    const scrolledY = window.scrollY;
                    const pullAfterScrollAllowed = !shouldBlock({startX: 100, startY: 100, currentX: 100, currentY: 115, target: body});
                    const swipeUpAfterScrollAllowed = !shouldBlock({startX: 100, startY: 120, currentX: 100, currentY: 100, target: body});
                    const scroller = document.createElement("div");
                    const child = document.createElement("div");
                    scroller.style.cssText = "height: 12px; overflow-y: auto;";
                    child.style.height = "40px";
                    scroller.appendChild(child);
                    body.appendChild(scroller);
                    scroller.scrollTop = 5;
                    const nestedScrolledTargetAllowed = !shouldBlock({startX: 100, startY: 100, currentX: 100, currentY: 115, target: child});
                    scroller.remove();
                    const lockStyle = getComputedStyle(root);
                    const result = {
                        topY,
                        maxScroll,
                        scrolledY,
                        pullAtTopBlocked,
                        swipeUpAtTopAllowed,
                        pullAfterScrollAllowed,
                        swipeUpAfterScrollAllowed,
                        nestedScrolledTargetAllowed,
                        twelvePixelPullAllowed,
                        overflowY: lockStyle.overflowY,
                        rootPosition: lockStyle.position,
                        bodyOverflowY: getComputedStyle(body).overflowY,
                        bodyPosition: getComputedStyle(body).position,
                        overscrollBehaviorY: lockStyle.overscrollBehaviorY
                    };
                    root.classList.remove("exam-offline-lock");
                    body.classList.remove("exam-offline-lock");
                    window.scrollTo(0, 0);
                    return result;
                }""", {"scrollableSource": scrollable_ancestor_guard, "predicateSource": pull_guard_predicate})
                assert offline_scroll_contract["maxScroll"] > 0, f"mobile exam fixture must have vertically scrollable content: {offline_scroll_contract}"
                assert offline_scroll_contract["scrolledY"] > 0, f"offline lock must preserve vertical page scrolling: {offline_scroll_contract}"
                assert offline_scroll_contract["pullAtTopBlocked"], f"downward pull from document top must be blocked: {offline_scroll_contract}"
                assert offline_scroll_contract["twelvePixelPullAllowed"], f"small downward movement must not be cancelled: {offline_scroll_contract}"
                assert offline_scroll_contract["swipeUpAtTopAllowed"], f"upward swipe must not be blocked: {offline_scroll_contract}"
                assert offline_scroll_contract["pullAfterScrollAllowed"], f"downward gesture after scrolling must remain native: {offline_scroll_contract}"
                assert offline_scroll_contract["swipeUpAfterScrollAllowed"], f"upward gesture after scrolling must remain native: {offline_scroll_contract}"
                assert offline_scroll_contract["nestedScrolledTargetAllowed"], f"gestures over an already-scrolled nested container must remain native: {offline_scroll_contract}"
                assert offline_scroll_contract["overflowY"] == "auto", f"offline lock must retain vertical overflow scrolling: {offline_scroll_contract}"
                assert offline_scroll_contract["bodyOverflowY"] == "auto", f"body must retain vertical overflow scrolling: {offline_scroll_contract}"
                assert offline_scroll_contract["rootPosition"] == "static" and offline_scroll_contract["bodyPosition"] == "static", f"root/body must not be fixed while offline: {offline_scroll_contract}"
                assert offline_scroll_contract["overscrollBehaviorY"] == "none", f"offline lock must suppress browser pull-to-refresh: {offline_scroll_contract}"
                assert "event.cancelable" in runner_source
                assert "if (deliveryMode === 'SEMI_ONLINE' && (!state.isReadyToSubmitPhase || state.networkOffline)) return;" in runner_source
                assert "if (deliveryMode === 'SEMI_ONLINE' && !state.isReadyToSubmitPhase) {" in runner_source
                assert not re.search(r"(?:html|body)[^{]*\{[^}]*touch-action\s*:\s*none|(?:html|body)[^{]*\{[^}]*overflow(?:-y)?\s*:\s*hidden", runner_source, re.I)

                touchmove_body = re.search(r"document.addEventListener\('touchmove', event => \{([\s\S]*?)\n    \}, \{ passive: false \}\);", runner_source).group(1)
                touchmove_contract = page.evaluate("""({handlerBody, predicateSource, scrollableSource}) => {
                    const shouldBlock = new Function(scrollableSource + "\\n" + predicateSource + "; return shouldBlockOfflinePullToRefresh;")();
                    const invoke = new Function("event", "pullGestureStart", "shouldBlockOfflinePullToRefresh", handlerBody);
                    document.documentElement.classList.add("exam-offline-lock");
                    const makeEvent = (cancelable) => {
                        let prevented = false;
                        return {event:{touches:[{clientX:100,clientY:113}],cancelable,target:document.body,preventDefault(){prevented=true;}}, wasPrevented:()=>prevented};
                    };
                    const nonCancelable = makeEvent(false);
                    invoke(nonCancelable.event,{x:100,y:100},shouldBlock);
                    const cancelable = makeEvent(true);
                    invoke(cancelable.event,{x:100,y:100},shouldBlock);
                    document.documentElement.classList.remove("exam-offline-lock");
                    return {nonCancelablePrevented:nonCancelable.wasPrevented(),cancelablePrevented:cancelable.wasPrevented()};
                }""", {"handlerBody": touchmove_body, "predicateSource": pull_guard_predicate, "scrollableSource": scrollable_ancestor_guard})
                assert not touchmove_contract["nonCancelablePrevented"], f"non-cancelable touchmove must never be prevented: {touchmove_contract}"
                assert touchmove_contract["cancelablePrevented"], f"cancelable downward pull at document top should be guarded: {touchmove_contract}"

                gate_function = re.search(r"    function syncSemiOnlineConnectionGate\(\) \{[\s\S]*?\n    \}", runner_source).group(0)
                lock_function = re.search(r"    function setRunnerLocked\(locked\) \{[\s\S]*?\n    \}", runner_source).group(0)
                controls_function = re.search(r"    function updateSemiOnlinePhaseControls\(\) \{[\s\S]*?\n    \}", runner_source).group(0)
                phase_function = re.search(r"    function setReadyToSubmitPhase\(ready\) \{[\s\S]*?\n    \}", runner_source).group(0)
                gate_contract = page.evaluate("""({gateSource, lockSource, controlsSource, phaseSource}) => {
                    const state = {attemptId:"attempt-16",networkOffline:false,isReadyToSubmitPhase:false,readyPhaseSynced:false,airplaneGateActive:false,fenceBlocked:false,attemptLocked:false,questions:Array.from({length:49},(_,i)=>({id:i})),current:15};
                    const deliveryMode = "SEMI_ONLINE";
                    const el = (id) => document.getElementById(id);
                    const refreshConnectivityStatus = () => Promise.resolve(true);
                    const run = new Function("state","deliveryMode","el","refreshConnectivityStatus",
                        lockSource + "\\n" + controlsSource + "\\n" + gateSource + "\\n" + phaseSource +
                        "; return {syncSemiOnlineConnectionGate,setReadyToSubmitPhase,updateSemiOnlinePhaseControls};");
                    const api = run(state,deliveryMode,el,refreshConnectivityStatus);
                    const runner = el("runner-panel"), gate = el("airplane-gate");
                    api.syncSemiOnlineConnectionGate();
                    const onlineWorkLocked = runner.inert && !gate.classList.contains("hidden")
                        && el("airplane-gate-title").textContent === "Koneksi Internet Terdeteksi!"
                        && getComputedStyle(el("question-input")).pointerEvents === "none";
                    state.networkOffline = true;
                    api.syncSemiOnlineConnectionGate();
                    const offlineWorkUnlocked = !runner.inert && gate.classList.contains("hidden");
                    state.networkOffline = false;
                    api.syncSemiOnlineConnectionGate();
                    const reconnectedWorkLocked = runner.inert && !gate.classList.contains("hidden");
                    state.networkOffline = true;
                    api.setReadyToSubmitPhase(true);
                    const finalOfflinePrompt = runner.inert && !gate.classList.contains("hidden")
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
                    const onlineGateRestored = runner.inert && !gate.classList.contains("hidden");
                    state.networkOffline = true;
                    api.setReadyToSubmitPhase(false);
                    return {onlineWorkLocked,offlineWorkUnlocked,reconnectedWorkLocked,finalOfflinePrompt,finalOnlineAwaitingSync,finalSubmitEnabled,onlineGateRestored};
                }""", {"gateSource":gate_function,"lockSource":lock_function,"controlsSource":controls_function,"phaseSource":phase_function})
                assert gate_contract["onlineWorkLocked"], f"online connection during exam must lock all question interactions: {gate_contract}"
                assert gate_contract["offlineWorkUnlocked"], f"airplane mode must unlock the current question: {gate_contract}"
                assert gate_contract["reconnectedWorkLocked"], f"mid-exam reconnection must relock the question area: {gate_contract}"
                assert gate_contract["finalOfflinePrompt"], f"final phase must instruct students to reconnect and offer return-to-work: {gate_contract}"
                assert gate_contract["finalOnlineAwaitingSync"], f"final phase should release online overlay but wait for verified sync: {gate_contract}"
                assert gate_contract["finalSubmitEnabled"], f"submit becomes enabled only after final sync: {gate_contract}"
                assert gate_contract["onlineGateRestored"], f"return-to-work must restore strict online blocker: {gate_contract}"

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
                assert drawer_style["zIndex"] == "50", f"mobile drawer must layer above the footer: {drawer_style}"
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
