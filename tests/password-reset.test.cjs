const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const source = fs.readFileSync(path.join(__dirname, '../js/password-reset.js'), 'utf8');
const validToken = 'a'.repeat(64);

function page(action, hash, response = { message: 'Success' }) {
    const calls = [];
    const button = { disabled: true };
    const form = { dataset: { action }, hidden: false, querySelector: () => button,
        addEventListener: (_event, handler) => { form.submit = handler; }, reset: () => { form.wasReset = true; } };
    const message = { textContent: '', classList: { add() {}, remove() {} } };
    const fields = { resetForm: form, resetMessage: message, email: { value: ' user@example.test ' },
        password: { value: 'new-pass-123' }, confirmPassword: { value: 'new-pass-123' } };
    const history = [];
    vm.runInNewContext(source, { document: { getElementById: id => fields[id] },
        window: { location: { hash, pathname: '/reset-password.html', search: '' },
            history: { replaceState: (...args) => history.push(args) } }, URLSearchParams, TextEncoder,
        MyPlannerAPI: { authenticate: async (...args) => { calls.push(JSON.parse(JSON.stringify(args))); if (response instanceof Error) throw response; return response; } } });
    return { calls, button, form, message, fields, history,
        submit: () => form.submit({ preventDefault() {} }) };
}

test('forgot form sends only the registered email, does not redirect', async () => {
    const p = page('forgot_password', '');
    await p.submit();
    assert.deepEqual(p.calls, [['forgot_password', { email: 'user@example.test' }]]);
    assert.equal(p.message.textContent, 'Success');
    assert.equal(p.button.disabled, false);
});
test('reset token is removed from URL, submitted with password, and form closes on success', async () => {
    const p = page('reset_password', '#token=' + validToken);
    assert.deepEqual(p.history, [[null, '', '/reset-password.html']]);
    await p.submit();
    assert.deepEqual(p.calls, [['reset_password', { token: validToken, password: 'new-pass-123', confirmPassword: 'new-pass-123' }]]);
    assert.equal(p.form.hidden, true);
    assert.equal(p.button.disabled, true);
    await p.submit();
    assert.equal(p.calls.length, 1);
});
test('invalid link disables the form and never calls API', () => {
    const p = page('reset_password', '#token=invalid');
    assert.equal(p.form.hidden, true);
    assert.equal(p.button.disabled, true);
    assert.equal(p.calls.length, 0);
});
test('mismatched passwords are rejected before request', async () => {
    const p = page('reset_password', '#token=' + validToken);
    p.fields.confirmPassword.value = 'mismatch';
    await p.submit();
    assert.equal(p.calls.length, 0);
    assert.match(p.message.textContent, /do not match/);
    assert.equal(p.button.disabled, false);
});
test('bcrypt byte limit is checked, including non-ASCII passwords', async () => {
    const p = page('reset_password', '#token=' + validToken);
    p.fields.password.value = p.fields.confirmPassword.value = 'é'.repeat(37);
    await p.submit();
    assert.equal(p.calls.length, 0);
    assert.match(p.message.textContent, /72 bytes/);
});
test('API errors leave the reset form usable', async () => {
    const p = page('reset_password', '#token=' + validToken, new Error('Expired link'));
    await p.submit();
    assert.equal(p.message.textContent, 'Expired link');
    assert.equal(p.form.hidden, false);
    assert.equal(p.button.disabled, false);
});
