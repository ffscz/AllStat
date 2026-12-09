// Passkeys (WebAuthn): přihlášení na admin/login.php a přidání passkey na admin/setup-2fa.php.
// Server (admin/passkey.php) vydá výzvu, prohlížeč ji podepíše v zařízení a server podpis ověří (lib/passkeys.php).
(() => {
    const T = window.allstatT || ((text) => text);
    const supported = Boolean(window.PublicKeyCredential && navigator.credentials && window.fetch);

    const toBuffer = (value) => {
        const base64 = value.replace(/-/g, '+').replace(/_/g, '/');
        const binary = atob(base64 + '='.repeat((4 - base64.length % 4) % 4));
        return Uint8Array.from(binary, (char) => char.charCodeAt(0)).buffer;
    };
    const toBase64url = (buffer) => {
        let binary = '';
        new Uint8Array(buffer).forEach((byte) => { binary += String.fromCharCode(byte); });
        return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    };

    // Chyba ze serveru (hláška pro uživatele) se odliší od chyby prohlížeče (DOMException).
    class ServerError extends Error {}

    const post = async (endpoint, fields) => {
        const body = new URLSearchParams();
        Object.entries(fields).forEach(([key, value]) => body.append(key, value));
        let data = null;
        try {
            const response = await fetch(endpoint, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' }, body });
            data = await response.json();
        } catch (error) {
            throw new ServerError(T('Server neodpověděl. Zkuste to prosím znovu.'));
        }
        if (!data || data.ok !== true) {
            throw new ServerError((data && typeof data.message === 'string') ? data.message : T('Server neodpověděl. Zkuste to prosím znovu.'));
        }
        return data;
    };

    const errorText = (error) => {
        if (error instanceof ServerError) { return error.message; }
        if (error && error.name === 'NotAllowedError') { return T('Ověření passkey se zrušilo nebo vypršel čas. Zkuste to znovu.'); }
        if (error && error.name === 'InvalidStateError') { return T('Tento passkey už je k účtu přidaný.'); }
        if (error && error.name === 'SecurityError') { return T('Passkey jde použít jen na adrese s doménovým jménem přes HTTPS.'); }
        return T('Passkey se nepodařilo použít. Zkuste to prosím znovu.');
    };

    const message = (root, text) => {
        const box = root.querySelector('[data-passkey-message]');
        if (!box) { return; }
        const target = box.querySelector('[data-passkey-message-text]') || box;
        target.textContent = text || '';
        box.hidden = !text;
    };

    // Přesměrování po úspěchu jen v rámci aplikace. Adresa, která se liší jen kotvou (#passkeys), by stránku nepřenačetla.
    const go = (url) => {
        const target = new URL(url, window.location.href);
        const here = new URL(window.location.href);
        if (target.origin !== here.origin || (target.pathname === here.pathname && target.search === here.search)) {
            if (target.origin === here.origin) { window.location.hash = target.hash; }
            window.location.reload();
            return;
        }
        window.location.assign(target.href);
    };

    // Odpověď prohlížeče ve tvaru PublicKeyCredential.toJSON() (ručně, toJSON() neumí všechny prohlížeče).
    const credentialJson = (credential) => {
        const response = credential.response;
        const json = { id: credential.id, rawId: toBase64url(credential.rawId), type: credential.type, response: { clientDataJSON: toBase64url(response.clientDataJSON) } };
        if (response.attestationObject) {
            json.response.attestationObject = toBase64url(response.attestationObject);
        }
        if (response.authenticatorData) {
            json.response.authenticatorData = toBase64url(response.authenticatorData);
            json.response.signature = toBase64url(response.signature);
            json.response.userHandle = response.userHandle ? toBase64url(response.userHandle) : null;
        }
        return JSON.stringify(json);
    };

    // Přihlášení: passkey si uživatel vybere v zařízení, e-mail se nezadává.
    const loginBox = document.querySelector('[data-passkey-login-box]');
    const loginButton = loginBox?.querySelector('[data-passkey-login]');
    if (loginBox && loginButton && supported) {
        loginBox.hidden = false;
        const form = document.querySelector('form.auth-form');
        const endpoint = loginButton.dataset.endpoint;
        loginButton.addEventListener('click', async () => {
            const csrf = form?.querySelector('[name=csrf]')?.value || '';
            const next = form?.querySelector('[name=next]')?.value || '';
            loginButton.disabled = true;
            message(loginBox, '');
            try {
                const options = await post(endpoint, { action: 'login_options', csrf });
                const publicKey = options.publicKey;
                publicKey.challenge = toBuffer(publicKey.challenge);
                publicKey.allowCredentials = [];
                const credential = await navigator.credentials.get({ publicKey });
                const result = await post(endpoint, { action: 'login_verify', csrf, next, credential: credentialJson(credential) });
                go(result.redirect);
            } catch (error) {
                message(loginBox, errorText(error));
                loginButton.disabled = false;
            }
        });
    }

    // Přidání passkey: heslo a kód z aplikace ověří server, pak zařízení vytvoří passkey.
    const registerForm = document.querySelector('form[data-passkey-register]');
    if (registerForm) {
        const buttons = () => registerForm.querySelectorAll('button[type=submit]');
        const enable = () => setTimeout(() => { buttons().forEach((button) => { button.disabled = false; }); }, 0);
        if (!supported) {
            message(registerForm, T('Tento prohlížeč passkeys nepodporuje. Zkuste aktuální Chrome, Edge, Safari nebo Firefox.'));
            buttons().forEach((button) => { button.disabled = true; });
        }
        registerForm.addEventListener('submit', async (event) => {
            event.preventDefault();
            if (!supported) { return; }
            const field = (name) => registerForm.querySelector('[name="' + name + '"]');
            const endpoint = registerForm.dataset.endpoint;
            const csrf = field('csrf')?.value || '';
            message(registerForm, '');
            try {
                const options = await post(endpoint, { action: 'register_options', csrf, name: field('name')?.value || '', password: field('password')?.value || '', totp_code: field('totp_code')?.value || '' });
                const publicKey = options.publicKey;
                publicKey.challenge = toBuffer(publicKey.challenge);
                publicKey.user.id = toBuffer(publicKey.user.id);
                publicKey.excludeCredentials = (publicKey.excludeCredentials || []).map((item) => ({ type: item.type, id: toBuffer(item.id) }));
                const credential = await navigator.credentials.create({ publicKey });
                const result = await post(endpoint, { action: 'register_verify', csrf, credential: credentialJson(credential) });
                go(result.redirect);
                return;
            } catch (error) {
                message(registerForm, errorText(error));
                // Kód z aplikace platí jen jednou, další pokus potřebuje nový.
                const code = field('totp_code');
                if (code) {
                    code.value = '';
                    code.dispatchEvent(new Event('input'));
                }
            }
            enable();
        });
    }
})();
