// Unit tests of the setup link's code (public/assets/js/setup-code.js).

import assert from 'node:assert/strict';
import { test } from 'node:test';

import { codeFromFragment } from '../../public/assets/js/setup-code.js';

test('the code of the installer link, as typed', () => {
    assert.equal(codeFromFragment('#code=ab12-cd34-ef56-ab78'), 'ab12-cd34-ef56-ab78');
    assert.equal(codeFromFragment('#code=ab12cd34ef56ab78'), 'ab12cd34ef56ab78');
    assert.equal(codeFromFragment('#code=AB12-CD34-EF56-AB78'), 'AB12-CD34-EF56-AB78');
});

test('anything else is no code', () => {
    assert.equal(codeFromFragment(''), null);
    assert.equal(codeFromFragment('#code='), null);
    assert.equal(codeFromFragment('#other=ab12-cd34-ef56-ab78'), null);
    assert.equal(codeFromFragment('#code=ab12-cd34-ef56-ab7'), null);
    assert.equal(codeFromFragment('#code=ab12-cd34-ef56-ab78<'), null);
    assert.equal(codeFromFragment('#code=<b>12-cd34-ef56-ab78'), null);
    assert.equal(codeFromFragment('#code=zz12-cd34-ef56-ab78'), null);
});
