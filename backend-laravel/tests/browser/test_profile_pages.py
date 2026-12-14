from pathlib import Path
import os
import shutil
import subprocess

from playwright.sync_api import sync_playwright

ROOT = Path(__file__).resolve().parents[2]
FIXTURES = Path(__file__).resolve().parent / ".artifacts"
CHROMIUM = os.environ.get("PLAYWRIGHT_CHROMIUM_EXECUTABLE") or shutil.which("chromium") or shutil.which("chromium-browser") or "/usr/bin/chromium"


def build_fixtures():
    subprocess.run(
        ["php", str(Path(__file__).with_name("render_profile_fixtures.php"))],
        cwd=ROOT,
        check=True,
        capture_output=True,
        text=True,
    )


def test_student_profile_page_in_real_chromium():
    build_fixtures()

    # This browser gate is intentionally scoped to Web Siswa. Admin and Guru
    # profile contracts are tested in their own workstream, not this PR.
    web_routes = (ROOT / "routes/web.php").read_text()
    assert "Route::get('/profile', \\App\\Livewire\\Student\\StudentProfilePage::class)->name('profile')" in web_routes

    errors = []
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(
            headless=True,
            executable_path=CHROMIUM,
            args=["--no-sandbox", "--disable-dev-shm-usage"],
        )
        page = browser.new_page(viewport={"width": 1365, "height": 900})
        page.on("pageerror", lambda error: errors.append(str(error)))

        # Student profile: personal biodata, student identity, class, account, and password.
        page.set_content((FIXTURES / "siswa.html").read_text(), wait_until="load")
        assert page.get_by_role("heading", name="Profil Saya").count() == 1
        for label in ["Identitas Pribadi", "Data Peserta Didik", "Kelas / Rombel", "Informasi Akun", "Keamanan Akun"]:
            assert page.get_by_role("heading", name=label).count() == 1, label
        for value in ["Jakarta", "Orang Tua Uji", "Jl. Contoh Uji Browser No. 1"]:
            assert page.get_by_text(value, exact=True).count() >= 1, value
        assert page.get_by_text("VI-A", exact=False).count() >= 1
        assert page.locator("#student-current-password").get_attribute("type") == "password"
        assert page.locator("#student-new-password").get_attribute("minlength") == "8"
        assert page.get_by_role("navigation", name="Navigasi Siswa").get_by_role("link", name="Profil Saya").count() == 1

        # Include the wider compact viewport seen on some Android browsers.
        for width in [769, 390]:
            page.set_viewport_size({"width": width, "height": 844})
            page.wait_for_timeout(100)
            dimensions = page.evaluate("({scroll: document.documentElement.scrollWidth, client: document.documentElement.clientWidth, display: getComputedStyle(document.querySelector('.student-profile-grid')).display, columns: getComputedStyle(document.querySelector('.student-profile-grid')).gridTemplateColumns})")
            assert dimensions["scroll"] <= dimensions["client"] + 1, {"width": width, **dimensions}
            assert dimensions["display"] == "grid", {"width": width, **dimensions}
            assert len(dimensions["columns"].split()) == 1, {"width": width, **dimensions}

        assert errors == [], errors
        browser.close()

    print("PASS: Chromium loaded the Student Blade profile fixture; profile sections, password controls, student navigation, 769px/390px overflow, and JS errors checked.")
