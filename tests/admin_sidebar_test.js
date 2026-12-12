const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const pages = {
    'admin.html': null,
    'admin_leave_requests.html': null,
    'admin_create_employee.html': '/admin/create-employee',
    'admin_manage_users.html': '/admin/manage-users',
    'admin_device_requests.html': '/admin/device-requests',
    'admin_policies.html': '/admin/policies',
    'admin_hris_clients.html': '/admin/integrations',
    'my_info.html': null,
    'settings.html': null,
};
const expectedLinks = [
    '/admin/create-employee',
    '/admin/manage-users',
    '/admin/device-requests',
    '/admin/policies',
    '/admin/integrations',
];

test('admin sidebar keeps the same ordered dropdown on every page', () => {
    for (const [file, active] of Object.entries(pages)) {
        const html = fs.readFileSync(path.join(__dirname, '../views', file), 'utf8');
        const toggle = html.match(/<button[^>]*class="([^"]*sidebar-group-toggle[^"]*)"[^>]*data-toggle-target="manage-users-submenu"[^>]*>/);
        const submenu = html.match(/<div class="([^"]*sidebar-submenu[^"]*)" id="manage-users-submenu">([\s\S]*?)<\/div>/);
        assert.ok(toggle, `${file}: missing dropdown toggle`);
        assert.ok(submenu, `${file}: missing submenu`);
        const links = [...submenu[2].matchAll(/<a href="([^"]+)" class="([^"]+)">/g)];
        assert.deepEqual(links.map(link => link[1]), expectedLinks, file);
        assert.deepEqual(links.filter(link => link[2].split(' ').includes('active')).map(link => link[1]), active ? [active] : [], file);
        assert.equal(toggle[1].split(' ').includes('open'), Boolean(active), file);
        assert.equal(submenu[1].split(' ').includes('open'), Boolean(active), file);
        assert.match(html, /initSidebarMenu\(\)/, `${file}: dropdown not initialized`);
    }
});

test('sidebar toggle closes and reopens the active submenu', () => {
    const app = fs.readFileSync(path.join(__dirname, '../public/js/app.js'), 'utf8');
    const start = app.indexOf('function initSidebarMenu()');
    const end = app.indexOf('\n// Managers get', start);
    assert.ok(start !== -1 && end !== -1);
    const classes = () => {
        const values = new Set(['open']);
        return { toggle: value => values.has(value) ? values.delete(value) : values.add(value), contains: value => values.has(value) };
    };
    const submenu = { classList: classes() };
    const toggle = {
        dataset: { toggleTarget: 'manage-users-submenu' },
        classList: classes(),
        addEventListener: (event, handler) => { toggle.click = handler; },
    };
    const context = {
        document: {
            querySelectorAll: () => [toggle],
            getElementById: id => id === 'manage-users-submenu' ? submenu : null,
        },
    };
    vm.runInNewContext(app.slice(start, end) + '\ninitSidebarMenu();', context);
    toggle.click({ preventDefault() {} });
    assert.equal(submenu.classList.contains('open'), false);
    assert.equal(toggle.classList.contains('open'), false);
    toggle.click({ preventDefault() {} });
    assert.equal(submenu.classList.contains('open'), true);
    assert.equal(toggle.classList.contains('open'), true);
});
