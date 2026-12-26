(() => {
    const panel = document.getElementById('passkey-panel');
    if (!panel) return;
    const status = document.getElementById('passkey-status');
    const post = async (name, data = {}) => {
        const url = new URL(panel.dataset[name], location.href);
        if (url.origin !== location.origin) throw new Error();
        const response = await fetch(url, {
            method: 'POST', credentials: 'same-origin', redirect: 'error', cache: 'no-store',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': panel.dataset.token },
            body: JSON.stringify(data),
        });
        if (!response.ok) throw new Error();
        return response.json();
    };
    const buttons = [...panel.querySelectorAll('button[data-action]')];
    for (const button of buttons) button.addEventListener('click', async () => {
        const action = button.dataset.action;
        const password = document.getElementById('passkey-password');
        const code = document.getElementById('passkey-code');
        if (action === 'remove' && !confirm('Remove this passkey from your account?')) return;
        if (action === 'authorize' && !password.value) { status.textContent = 'Enter your current password.'; return; }
        if (['enroll', 'remove'].includes(action) && !/^[0-9]{6}$/.test(code.value)) { status.textContent = 'Enter the six-digit email code.'; return; }
        for (const b of buttons) b.disabled = true;
        status.textContent = 'Please wait…';
        try {
            if (action === 'authorize') {
                await post('authorize', { password: password.value });
                status.textContent = 'Email code sent. Enter it to add or remove a passkey.';
                code.focus();
                return;
            }
            let result;
            if (action === 'remove') {
                result = await post('remove', { code: code.value, id: Number(button.dataset.id) });
            } else {
                const create = action === 'enroll';
                const parse = create ? PublicKeyCredential.parseCreationOptionsFromJSON : PublicKeyCredential.parseRequestOptionsFromJSON;
                if (!window.isSecureContext || !parse || !PublicKeyCredential.prototype.toJSON) throw new Error();
                const options = await post(create ? 'enroll' : 'start', create ? { code: code.value } : {});
                const publicKey = parse.call(PublicKeyCredential, options);
                const key = create ? await navigator.credentials.create({ publicKey }) : await navigator.credentials.get({ publicKey });
                result = await post(create ? 'save' : 'finish', key.toJSON());
            }
            const next = new URL(result.redirect, location.href);
            if (next.origin !== location.origin) throw new Error();
            location.assign(next);
        } catch {
            status.textContent = action === 'login' ? 'Could not sign in. Verify your email first or use your password.' : 'Could not complete this change. Check your device and request a fresh code after the cooldown.';
        } finally {
            if (password) password.value = '';
            if (code) code.value = '';
            for (const b of buttons) b.disabled = false;
        }
    });
})();
