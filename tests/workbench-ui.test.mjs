import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

function workbenchUi() {
    class Element {
        constructor(tag) { this.tag = tag; this.children = []; this.textContent = ''; }
        append(...children) { this.children.push(...children); }
        classList = {add() {}};
        addEventListener(name, listener) { this[name] = listener; }
        setAttribute(name, value) { this[name] = value; }
        querySelectorAll() { return []; }
    }
    const main = new Element('main');
    const notice = new Element('p');
    const document = {getElementById: () => main, querySelector: () => notice, createElement: tag => new Element(tag)};
    const source = readFileSync(new URL('../ui/workbench/workbench.js', import.meta.url), 'utf8')
        .replace(/^import .*?;\n/, '')
        .split("document.getElementById('refresh').addEventListener")[0];
    const context = vm.createContext({document, Node: Element});
    vm.runInContext(source, context);
    const frames = [];
    context.embedded = (...args) => frames.push(args);
    return {context, frames, Element, setState(value) { context.nextState = value; vm.runInContext('state = nextState;', context); delete context.nextState; }};
}

test('only a bundled version offers offline scenarios and sends its own execution ID', async () => {
    const app = workbenchUi();
    app.setState({sources: [], packages: [
        {manifest: {}, execution_revision: 'legacy'},
        {manifest: {}, execution_revision: 'current', scenario_counts: {'identity.describe': 1, 'orders.reship': 3}},
        {manifest: {manifest_version: 3}, execution_revision: 'events'},
    ]});
    let rows, request;
    app.context.table = (_parent, _headers, data) => { rows = data; };
    app.context.action = (...args) => { request = args; };
    app.context.packagesPage();
    assert.equal(rows[0][3].children.length, 1);
    const run = rows[1][3].children[0];
    assert.equal(run.textContent, 'Run 4 scenarios');
    await run.click();
    assert.equal(request[0], 'package.scenarios');
    assert.equal(request[1].execution_revision, 'current');
    assert.match(request[2], /including 3 for reshipments/);
    const buttons = rows[2][3].children.filter(child => child.tag === 'button');
    assert.deepEqual(Array.from(buttons, button => button.textContent), ['Run smoke checks']);
    await buttons[0].click();
    assert.equal(request[0], 'package.scenarios');
    assert.equal(request[1].execution_revision, 'events');
});

test('legacy diagnostics uses an explicit host fallback on every modern surface', () => {
    const app = workbenchUi();
    for (const surface of ['connection.setup', 'catalog.item.mapping', 'pharmacy.order.details', 'sender.order.details']) {
        const parent = new app.Element('main');
        const custom = app.context.packageView({}, {manifest: {ui: {profile: 'static-v1', entrypoint: 'ui/index.html'}}}, surface, parent);
        assert.equal(custom, false);
        assert.equal(app.frames.length, 0);
        assert.match(parent.children[0].textContent, /legacy diagnostics screen/);
        assert.match(parent.children[0].textContent, /host controls/);
    }
});

test('only a declared custom surface opens a package frame', () => {
    const app = workbenchUi();
    const pkg = {manifest: {ui: {profile: 'static-v1', entrypoint: 'ui/index.html', surfaces: ['connection.setup']}}};
    const parent = new app.Element('main');
    assert.equal(app.context.packageView({uuid: 'connection'}, pkg, 'connection.setup', parent), true);
    assert.equal(app.frames.length, 1);
    assert.equal(app.frames[0][1], 'connection.setup');
    assert.equal(parent.children.length, 0);
    assert.equal(app.context.packageView({}, pkg, 'catalog.item.mapping', parent), false);
    assert.equal(app.frames.length, 1);
    assert.match(parent.children[0].textContent, /does not declare a custom view/);
});

test('packages without UI use native controls and empty schemas are explained', () => {
    const app = workbenchUi();
    const parent = new app.Element('main');
    assert.equal(app.context.packageView({}, {manifest: {}}, 'connection.setup', parent), false);
    assert.equal(parent.children.length, 0);
    const settings = app.context.schemaForm({type: 'object', properties: {}, required: []});
    assert.equal(settings.fields.children[0].textContent, 'This schema does not require any fields.');
    assert.equal(JSON.stringify(settings.values()), '{}');
    assert.equal(settings.valid(), true);
    const credentials = app.context.schemaForm({type: 'object', properties: {}, required: []}, {}, true);
    assert.equal(credentials.fields.children[0].textContent, 'This package does not require API credentials.');
});


test('native timezone fallback uses the exact host catalog labels and preserves aliases beyond Intl', () => {
    const app = workbenchUi();
    const zones = JSON.parse(readFileSync(new URL('../contracts/timezones.json', import.meta.url), 'utf8'));
    const browserZones = new Set(Intl.supportedValuesOf('timeZone'));
    const alias = zones.find(({value}) => value !== 'UTC' && !browserZones.has(value));
    assert.ok(alias, 'shared PHP timezone catalog includes an identifier absent from this browser catalog');
    app.setState({reference_timezones: zones});
    app.context.Intl = {supportedValuesOf() { throw new Error('browser timezone inventory must not replace the host catalog'); }};
    const form = app.context.schemaForm({type: 'object', properties: {timezone_name: {type: 'string', title: 'Time zone'}}, required: ['timezone_name']}, {timezone_name: alias.value});
    const select = form.fields.children[0].children.find(({tag}) => tag === 'select');
    assert.ok(select, 'timezone settings remain a dropdown without browser Intl discovery');
    assert.deepEqual(Array.from(select.children, ({value, textContent}) => [value, textContent]), [['', 'Choose a time zone'], ...zones.map(({value, label}) => [value, label])]);
    assert.equal(select.value, alias.value);
    assert.equal(form.values().timezone_name, alias.value);
    assert.equal(select.children.find(({value}) => value === 'America/New_York').textContent, 'Eastern Time (America/New_York)');
});

test('a saved valid timezone alias outside the offered catalog stays selected', () => {
    const app = workbenchUi();
    app.setState({reference_timezones: [{value: 'UTC', label: 'Coordinated Universal Time (UTC)'}]});
    const form = app.context.schemaForm({type: 'object', properties: {timezone_name: {type: 'string'}}, required: ['timezone_name']}, {timezone_name: 'US/Eastern'});
    const select = form.fields.children[0].children.find(({tag}) => tag === 'select');
    assert.deepEqual(Array.from(select.children, ({value, textContent}) => [value, textContent]), [['', 'Choose a time zone'], ['UTC', 'Coordinated Universal Time (UTC)'], ['US/Eastern', 'US/Eastern']]);
    assert.equal(select.value, 'US/Eastern');
    assert.equal(form.values().timezone_name, 'US/Eastern');
});
