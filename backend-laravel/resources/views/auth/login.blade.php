<!DOCTYPE html>
<html lang="id">
<head>
    @php
        $loginBrandingService = app(\App\Services\TenantBrandingService::class);
        $loginTenant = $loginBrandingService->currentSchoolProfile();
        $loginLogoUrl = $loginBrandingService->publicUrl($loginTenant?->logoPath);
        $loginFavicon = $loginBrandingService->faviconAttributes($loginTenant?->faviconPath ?: $loginTenant?->logoPath);
    @endphp
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $loginTenant?->shortName ?: ($loginTenant?->name ?: 'Login CBT Madrasah') }}</title>
    @if($loginFavicon)
        <link rel="icon" type="{{ $loginFavicon['mime'] }}" href="{{ $loginFavicon['url'] }}">
    @else
        <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">
    @endif
    <link rel="stylesheet" href="{{ asset('css/student-portal.css') }}">
    <style>
        body { font-family: ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; }
    </style>
</head>
<body class="bg-contentBg text-textPrimary flex items-center justify-center min-h-screen p-4 sm:p-6">
    <div class="max-w-md w-full bg-white border border-cardBorder rounded-3xl p-6 sm:p-8 shadow-2xl space-y-6">

        <!-- Branding Header -->
        <div class="text-center space-y-2">
            @if($loginLogoUrl)
                <div style="width: 84px; height: 84px; margin: 0 auto;"><img src="{{ $loginLogoUrl }}" alt="Logo {{ $loginTenant?->name ?: 'Madrasah' }}" class="mx-auto h-20 w-20 bg-transparent object-contain sm:h-24 sm:w-24" style="width: 84px; height: 84px; max-width: 84px; max-height: 84px; object-fit: contain; background: transparent;"></div>
            @else
                <div class="w-16 h-16 rounded-2xl bg-emerald-600 text-white flex items-center justify-center font-bold text-3xl mx-auto shadow-lg shadow-emerald-600/30">C</div>
            @endif
            <h1 class="text-2xl font-bold text-navy-900 tracking-tight">{{ $loginTenant?->shortName ?: ($loginTenant?->name ?: 'CBT MADRASAH') }}</h1>
            <p class="text-xs font-semibold text-textSecondary uppercase tracking-wider">Portal Ujian & Administrasi Madrasah</p>
            <div class="inline-flex items-center gap-1.5 px-3 py-1 bg-emerald-50 text-emerald-700 rounded-full text-xs font-bold border border-emerald-200">
                <span class="w-2 h-2 rounded-full bg-emerald-600 animate-pulse"></span> Platform Asesmen Digital Modern
            </div>
        </div>

        <!-- Status Message Alert -->
        @if (session('status'))
            <div class="bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs rounded-2xl p-4 flex items-start gap-3">
                <svg class="w-5 h-5 text-emerald-600 shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/>
                </svg>
                <div class="font-medium">{{ session('status') }}</div>
            </div>
        @endif

        <!-- Error Messages Alert -->
        @if ($errors->any())
            <div class="bg-red-50 border border-red-200 text-red-800 text-xs rounded-2xl p-4 space-y-1.5">
                <div class="flex items-center gap-2 font-bold text-red-900">
                    <svg class="w-4 h-4 text-red-600 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                    </svg>
                    <span>Autentikasi Gagal</span>
                </div>
                <ul class="list-disc list-inside space-y-1 text-red-700 font-medium pl-1">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <!-- Login Form -->
        <form action="/login" method="POST" id="loginForm" class="space-y-4">
            @csrf
            <input type="hidden" id="device_binding_id" name="device_binding_id" value="">

            <!-- Identitas pengguna -->
            <div>
                <label for="identifier" class="block text-xs font-bold text-navy-900 uppercase tracking-wider mb-1.5">
                    Username Admin / NIP / NIK / NISN <span class="text-red-500">*</span>
                </label>
                <div class="relative">
                    <input type="text" id="identifier" name="identifier" value=""
                        placeholder="Username Admin, NIP ASN, NIK Guru Honorer, atau NISN Siswa" required autofocus autocomplete="username"
                        class="w-full px-4 py-3 bg-contentBg border border-cardBorder rounded-xl text-sm text-navy-900 placeholder-gray-400 focus:outline-none focus:ring-2 focus:ring-emerald-600 focus:bg-white transition">
                </div>
                <p class="text-[11px] text-textSecondary mt-1">Admin: username · Guru PNS/PPPK: NIP 18 digit · Guru Honorer: NIK 16 digit · Siswa: NISN 10 digit.</p>
            </div>

            <!-- Password -->
            <div>
                <label for="password" class="block text-xs font-bold text-navy-900 uppercase tracking-wider mb-1.5">
                    Kata Sandi (Password) <span class="text-red-500">*</span>
                </label>
                <div class="relative">
                    <input type="password" id="password" name="password" required
                        placeholder="••••••••"
                        class="w-full pl-4 pr-12 py-3 bg-contentBg border border-cardBorder rounded-xl text-sm text-navy-900 placeholder-gray-400 focus:outline-none focus:ring-2 focus:ring-emerald-600 focus:bg-white transition">
                    <button type="button" onclick="togglePasswordVisibility()"
                        class="absolute right-3 top-1/2 -translate-y-1/2 text-textSecondary hover:text-navy-900 p-1 transition"
                        title="Tampilkan / Sembunyikan Password">
                        <svg id="eyeIcon" class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>
                        </svg>
                        <svg id="eyeOffIcon" class="w-5 h-5 hidden" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858-5.908a9.957 9.957 0 014.122-.963c4.478 0 8.268 2.943 9.543 7a10.025 10.025 0 01-4.132 5.411m-6.165-4.516a3 3 0 003.829-3.829m-3.829 3.829L3 3l18 18"/>
                        </svg>
                    </button>
                </div>
            </div>

            <!-- Remember Me -->
            <div class="flex items-center justify-between pt-1">
                <label class="flex items-center gap-2 cursor-pointer">
                    <input type="checkbox" name="remember" class="w-4 h-4 text-emerald-600 rounded border-cardBorder focus:ring-emerald-500">
                    <span class="text-xs font-semibold text-textSecondary">Ingat Saya di Perangkat Ini</span>
                </label>
            </div>

            <!-- Submit Button with Loading State -->
            <button type="submit" id="submitBtn"
                class="w-full py-3.5 bg-emerald-600 hover:bg-emerald-700 active:bg-emerald-800 text-white font-bold text-sm rounded-xl transition shadow-lg shadow-emerald-600/30 flex items-center justify-center gap-2">
                <svg id="spinner" class="w-4 h-4 text-white animate-spin hidden" fill="none" viewBox="0 0 24 24">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                </svg>
                <span id="btnText">Masuk ke CBT Madrasah</span>
            </button>
        </form>

        <div class="space-y-3 text-center">
            <div class="flex items-center gap-3 text-xs font-semibold text-textSecondary"><span class="h-px flex-1 bg-cardBorder"></span><span>atau</span><span class="h-px flex-1 bg-cardBorder"></span></div>
            <button type="button" id="passkeyLoginButton" class="w-full rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-bold text-emerald-800 transition hover:bg-emerald-100">
                Masuk dengan Sidik Jari / PIN Perangkat
            </button>
            <p id="passkeyLoginMessage" role="status" aria-live="polite" class="text-xs text-textSecondary"></p>
        </div>

        <!-- Footer Links -->
        <div class="pt-4 border-t border-cardBorder text-center space-y-2">
            <a href="/system-status" class="text-xs font-semibold text-emerald-700 hover:text-emerald-800 transition inline-flex items-center gap-1">
                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                </svg>
                Lihat Landing Page & Status API Sistem
            </a>
            <p class="text-[11px] text-textSecondary">© {{ date('Y') }} CBT Madrasah — Platform Asesmen Digital untuk Madrasah</p>
        </div>
    </div>

    <script>
        function togglePasswordVisibility() {
            const passwordInput = document.getElementById('password');
            const eyeIcon = document.getElementById('eyeIcon');
            const eyeOffIcon = document.getElementById('eyeOffIcon');

            if (passwordInput.type === 'password') {
                passwordInput.type = 'text';
                eyeIcon.classList.add('hidden');
                eyeOffIcon.classList.remove('hidden');
            } else {
                passwordInput.type = 'password';
                eyeIcon.classList.remove('hidden');
                eyeOffIcon.classList.add('hidden');
            }
        }

        const passkeyLoginButton = document.getElementById('passkeyLoginButton');
        const passkeyLoginOptionsUrl = @json(route('passkeys.login.options', [], false));
        const passkeyLoginUrl = @json(route('passkeys.login', [], false));
        const passkeyLoginMessage = document.getElementById('passkeyLoginMessage');
        const encodeBase64Url = buffer => {
            const bytes = new Uint8Array(buffer);
            let binary = '';
            bytes.forEach(byte => binary += String.fromCharCode(byte));
            return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/g, '');
        };
        const decodeBase64Url = value => {
            const base64 = value.replace(/-/g, '+').replace(/_/g, '/') + '='.repeat((4 - value.length % 4) % 4);
            const binary = atob(base64);
            const bytes = new Uint8Array(binary.length);
            for (let i = 0; i < binary.length; i++) bytes[i] = binary.charCodeAt(i);
            return bytes.buffer;
        };
        const passkeySupported = window.isSecureContext && 'PublicKeyCredential' in window && navigator.credentials;
        if (!passkeySupported) {
            passkeyLoginButton.disabled = true;
            passkeyLoginMessage.textContent = 'Perangkat atau browser ini belum mendukung Passkey. Gunakan login Username dan Password.';
        }
        passkeyLoginButton.addEventListener('click', async () => {
            if (!passkeySupported) return;
            passkeyLoginButton.disabled = true;
            passkeyLoginMessage.textContent = 'Menyiapkan login Passkey...';
            try {
                const token = document.querySelector('#loginForm input[name="_token"]')?.value;
                const request = async (url, body = {}) => {
                    const response = await fetch(url, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': token },
                        body: JSON.stringify(body)
                    });
                    const data = await response.json().catch(() => ({}));
                    if (!response.ok) throw new Error(data.message || 'Permintaan Passkey gagal.');
                    return data;
                };
                const optionsResponse = await request(passkeyLoginOptionsUrl);
                const publicKey = optionsResponse.publicKey;
                publicKey.challenge = decodeBase64Url(publicKey.challenge);
                if (publicKey.allowCredentials) {
                    publicKey.allowCredentials = publicKey.allowCredentials.map(item => ({ ...item, id: decodeBase64Url(item.id) }));
                }
                const credential = await navigator.credentials.get({ publicKey });
                if (!credential) throw new Error('Login Passkey dibatalkan.');
                const assertion = {
                    id: credential.id,
                    rawId: encodeBase64Url(credential.rawId),
                    type: credential.type,
                    response: {
                        clientDataJSON: encodeBase64Url(credential.response.clientDataJSON),
                        authenticatorData: encodeBase64Url(credential.response.authenticatorData),
                        signature: encodeBase64Url(credential.response.signature),
                        userHandle: credential.response.userHandle ? encodeBase64Url(credential.response.userHandle) : null
                    },
                    clientExtensionResults: credential.getClientExtensionResults()
                };
                const result = await request(passkeyLoginUrl, { credential: assertion, device_binding_id: getPersistentDeviceBinding() });
                if (!result.redirect_url) throw new Error('Server tidak memberikan alamat tujuan setelah login.');
                window.location.assign(result.redirect_url);
            } catch (error) {
                passkeyLoginMessage.textContent = error.name === 'NotAllowedError'
                    ? 'Permintaan Passkey dibatalkan atau tidak diselesaikan. Silakan coba lagi atau gunakan password.'
                    : (error.message || 'Login Passkey gagal. Silakan gunakan Username dan Password.');
                passkeyLoginButton.disabled = false;
            }
        });

        const loginDeviceBindingKey = 'niskala_cbt_student_device_binding_v1';
        const loginDeviceBindingInput = document.getElementById('device_binding_id');
        function getPersistentDeviceBinding() {
            try {
                let value = window.localStorage.getItem(loginDeviceBindingKey);
                if (!/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i.test(value || '')) {
                    value = window.crypto.randomUUID();
                    window.localStorage.setItem(loginDeviceBindingKey, value);
                }
                return value;
            } catch (_) {
                return '';
            }
        }
        loginDeviceBindingInput.value = getPersistentDeviceBinding();

        document.getElementById('loginForm').addEventListener('submit', function() {
            loginDeviceBindingInput.value = getPersistentDeviceBinding();
            const btn = document.getElementById('submitBtn');
            const spinner = document.getElementById('spinner');
            const btnText = document.getElementById('btnText');

            btn.disabled = true;
            btn.classList.add('opacity-75', 'cursor-not-allowed');
            spinner.classList.remove('hidden');
            btnText.textContent = 'Memproses Login...';
        });
    </script>
</body>
</html>
