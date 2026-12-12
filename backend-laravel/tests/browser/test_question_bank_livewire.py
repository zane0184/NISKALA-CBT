import os
import re

from playwright.sync_api import expect, sync_playwright


BASE_URL = os.environ.get("APP_URL", "http://127.0.0.1:8080").rstrip("/")
TEACHER_NIK = "3174010101900091"
TEACHER_PASSWORD = "password"


def test_authenticated_question_bank_livewire_actions():
    browser_errors = []
    livewire_responses = []
    livewire_script_responses = []

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch()
        page = browser.new_page()

        page.on(
            "console",
            lambda message: browser_errors.append(f"console.{message.type}: {message.text}")
            if message.type == "error"
            else None,
        )
        page.on("pageerror", lambda error: browser_errors.append(f"pageerror: {error}"))
        page.on(
            "response",
            lambda response: livewire_responses.append(response.status)
            if "/livewire/update" in response.url and response.request.method == "POST"
            else None,
        )
        page.on(
            "response",
            lambda response: livewire_script_responses.append(response.status)
            if "livewire.js" in response.url
            else None,
        )

        page.goto(f"{BASE_URL}/login", wait_until="domcontentloaded")
        page.locator("#identifier").fill(TEACHER_NIK)
        page.locator("#password").fill(TEACHER_PASSWORD)
        page.locator("#loginForm button[type='submit']").click()
        page.wait_for_url("**/guru/dashboard", timeout=30000)
        page.goto(BASE_URL + "/guru/bank-soal", wait_until="domcontentloaded")
        expect(page.get_by_role("heading", name="Bank Soal & Modul Asesmen")).to_be_visible()

        assert livewire_script_responses and all(
            status == 200 for status in livewire_script_responses
        ), f"Livewire JavaScript did not load successfully: {livewire_script_responses}"

        edit_button = page.get_by_role("button", name=re.compile(r"Edit"))
        with page.expect_response(
            lambda response: "/livewire/update" in response.url
            and response.request.method == "POST"
        ) as edit_response:
            edit_button.click()
        assert edit_response.value.status == 200
        edit_modal = page.locator('[wire\\:key^="question-editor-modal"]')
        expect(edit_modal.get_by_role("heading", name="Edit Soal")).to_be_visible()
        expect(edit_modal.locator('input[type="number"]').first).to_have_value("2.86")

        editor_surface = edit_modal.locator('[data-editor-content]')
        rtl_button = edit_modal.get_by_role("button", name="RTL Arab")
        rtl_button.click()
        rtl_wrapper = editor_surface.locator('[data-editor-rtl-wrapper]')
        expect(rtl_wrapper).to_have_attribute("dir", "rtl")
        expect(rtl_button).to_have_attribute("aria-pressed", "true")
        rtl_button.click()
        expect(rtl_wrapper).to_have_attribute("dir", "ltr")
        expect(rtl_wrapper).to_have_css("text-align", "left")
        expect(rtl_button).to_have_attribute("aria-pressed", "false")
        expect(editor_surface.locator('[data-editor-command="justifyLeft"]')).to_have_attribute("aria-pressed", "true")
        option_a = edit_modal.locator('[data-math-input-target="optionA"]').first
        option_a.fill("nilai ")
        edit_modal.locator('[data-math-open="optionA"]').first.click()
        math_dialog = edit_modal.get_by_role("dialog", name="Editor & Palet Rumus Matematika")
        expect(math_dialog).to_be_visible()
        math_dialog.locator("[data-math-input]").fill(r"\frac{1}{2}")
        math_dialog.get_by_role("button", name="Sisipkan ke Soal / Jawaban").click()
        expect(option_a).to_have_value("nilai 1⁄2")
        livewire_option_value = edit_modal.evaluate("""modal => {
            const component = modal.closest('[wire\\:id]');
            return Livewire.find(component.getAttribute('wire:id')).get('optionA');
        }""")
        assert livewire_option_value == "nilai 1⁄2"
        edit_modal.get_by_role("button", name=re.compile(r"Tabel 2×2")).click()
        expect(editor_surface.locator("table tr")).to_have_count(2)
        expect(editor_surface.locator("table tr").first.locator("td")).to_have_count(2)

        edit_modal.get_by_role("button", name=re.compile(r"fx Rumus")).click()
        math_dialog = edit_modal.get_by_role("dialog", name="Editor & Palet Rumus Matematika")
        expect(math_dialog).to_be_visible()
        math_dialog.locator("[data-math-input]").fill("2.86")
        math_dialog.get_by_role("button", name="Sisipkan ke Soal / Jawaban").click()
        expect(editor_surface).to_contain_text("2.86")
        expect(edit_modal.get_by_role("button", name=re.compile(r"Insert Gambar"))).to_be_enabled()

        edit_modal.locator("button").first.click()
        expect(edit_modal).to_have_count(0)

        expect(page.get_by_role("button", name="Salin Soal")).to_have_count(0)
        with page.expect_response(
            lambda response: "/livewire/update" in response.url
            and response.request.method == "POST"
        ) as copy_response:
            page.get_by_role("button", name="Salin Mapel Soal").click()
        assert copy_response.value.status == 200

        copy_modal = page.locator('[wire\\:key="question-bulk-copy-modal"]')
        expect(copy_modal.get_by_role("heading", name="Salin Mapel Soal")).to_be_visible()
        for label in [
            "1. Tahun Ajaran",
            "2. Semester",
            "3. Mata Pelajaran",
            "4. Tingkatan Kelas",
            "5. Rombel Sumber",
            "1. Mata Pelajaran Tujuan",
            "2. Tingkatan Kelas Tujuan",
            "3. Rombel Tujuan",
        ]:
            expect(copy_modal.get_by_text(label, exact=True)).to_be_visible()
        expect(copy_modal.locator("select")).to_have_count(9)
        copy_modal.get_by_label(re.compile(r"3\. Rombel Tujuan")).select_option(label="IV-B (0 soal)")

        with page.expect_response(
            lambda response: "/livewire/update" in response.url
            and response.request.method == "POST"
        ) as confirm_copy_response:
            copy_modal.get_by_role("button", name="Salin Paket Soal").click()
        assert confirm_copy_response.value.status == 200
        expect(
            page.get_by_text(re.compile(r"Berhasil menyalin \d+ soal ke rombel tujuan sebagai DRAFT\."))
        ).to_be_visible()
        expect(page.get_by_text(re.compile(r"SALIN-[A-Z0-9]+")).first).to_be_visible()

        copied_card = page.locator('[wire\\:key^="question-card-"]').filter(
            has=page.get_by_text(re.compile(r"SALIN-[A-Z0-9]+"))
        )
        expect(copied_card).to_have_count(1)

        with page.expect_response(
            lambda response: "/livewire/update" in response.url
            and response.request.method == "POST"
        ) as publish_response:
            copied_card.get_by_role("button", name="Publikasikan").click()
        assert publish_response.value.status == 200
        expect(copied_card).to_contain_text("PUBLISHED")

        with page.expect_response(
            lambda response: "/livewire/update" in response.url
            and response.request.method == "POST"
        ) as archive_open_response:
            copied_card.get_by_role("button", name=re.compile(r"Arsipkan")).click()
        assert archive_open_response.value.status == 200
        archive_modal = page.locator('[wire\\:key^="question-archive-modal"]')
        expect(archive_modal.get_by_role("heading", name="Konfirmasi Hapus Soal")).to_be_visible()

        with page.expect_response(
            lambda response: "/livewire/update" in response.url
            and response.request.method == "POST"
        ) as archive_confirm_response:
            archive_modal.get_by_role("button", name="Ya, Hapus Soal").click()
        assert archive_confirm_response.value.status == 200
        expect(copied_card).to_have_count(0)

        assert livewire_responses and all(
            status == 200 for status in livewire_responses
        ), f"Livewire update request failed: {livewire_responses}"
        assert not browser_errors, "Browser errors detected: " + " | ".join(browser_errors)

        browser.close()
