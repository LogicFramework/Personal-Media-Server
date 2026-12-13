// The server list of a browser: address rules and the one-selected rule. Run: node --test tests/js

import assert from 'node:assert/strict';
import { test } from 'node:test';

import {
    add, ensureCurrent, parseServerUrl, remove, sanitize, select,
} from '../../public/assets/js/servers-store.js';

test('accepts an https origin and keeps only the origin', () => {
    assert.deepEqual(parseServerUrl('https://media.example.com/'), { ok: true, origin: 'https://media.example.com', plainHttp: false });
    assert.equal(parseServerUrl('https://media.example.com:8443').origin, 'https://media.example.com:8443');
});

test('rejects credentials, paths, queries and fragments', () => {
    assert.equal(parseServerUrl('https://me:pw@media.example.com/').reason, 'credentials');
    assert.equal(parseServerUrl('https://media.example.com/app').reason, 'path');
    assert.equal(parseServerUrl('https://media.example.com/?a=1').reason, 'query');
    assert.equal(parseServerUrl('https://media.example.com/#x').reason, 'fragment');
    assert.equal(parseServerUrl('ftp://media.example.com').reason, 'scheme');
    assert.equal(parseServerUrl('not a url').reason, 'url');
});

test('plain http only for local names', () => {
    assert.equal(parseServerUrl('http://192.168.1.20:7890').ok, true);
    assert.equal(parseServerUrl('http://localhost:7890').plainHttp, true);
    assert.equal(parseServerUrl('http://nas.local').ok, true);
    assert.equal(parseServerUrl('http://media.example.com').reason, 'insecure');
    assert.equal(parseServerUrl('http://8.8.8.8').reason, 'insecure');
});

test('add refuses duplicates and bad names; one selected at a time', () => {
    let list = ensureCurrent([], 'https://a.example.com', 'A');
    assert.equal(list.length, 1);
    assert.equal(list[0].selected, true);
    const added = add(list, 'B', 'https://b.example.com');
    assert.equal(added.ok, true);
    assert.equal(add(added.list, 'B2', 'https://b.example.com/').reason, 'duplicate');
    assert.equal(add(added.list, '  ', 'https://c.example.com').reason, 'name');
    list = select(added.list, 'https://b.example.com');
    assert.equal(list.filter((e) => e.selected).length, 1);
    assert.equal(remove(list, 'https://b.example.com').length, 1);
});

test('sanitize drops bad entries and extra selections', () => {
    const list = sanitize([
        { name: 'A', url: 'https://a.example.com', selected: true },
        { name: 'B', url: 'https://b.example.com', selected: true },
        { name: 'C', url: 'https://u:p@c.example.com', selected: false },
        { name: '', url: 'https://d.example.com' },
    ]);
    assert.deepEqual(list.map((e) => e.selected), [true, false]);
});
