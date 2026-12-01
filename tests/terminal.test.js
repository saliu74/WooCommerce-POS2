/**
 * Checks for the terminal's inline JavaScript (templates/pos-terminal.php).
 * Run with:  node tests/terminal.test.js
 *
 * 1. Every inline <script> block parses (PHP tags replaced with a literal).
 * 2. The HTML/JS escaping helpers behave as the templates rely on.
 */
'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');
const assert = require('assert');

const templatePath = path.join(__dirname, '..', 'templates', 'pos-terminal.php');
const template = fs.readFileSync(templatePath, 'utf8');

let failures = 0;
function test(name, fn) {
  try {
    fn();
    console.log('  ok    ' + name);
  } catch (err) {
    failures++;
    console.log('  FAIL  ' + name + '\n        ' + err.message);
  }
}

const scripts = [...template.matchAll(/<script>([\s\S]*?)<\/script>/g)]
  .map((m) => m[1].replace(/<\?php[\s\S]*?\?>/g, '0'));

console.log('Terminal script');

test('inline scripts were found', () => {
  assert.ok(scripts.length > 0, 'no <script> blocks found');
});

test('inline scripts parse', () => {
  scripts.forEach((src, i) => {
    try {
      new vm.Script(src, { filename: 'pos-terminal-script-' + i + '.js' });
    } catch (err) {
      throw new Error('script #' + i + ': ' + err.message);
    }
  });
});

test('no Tailwind CDN is loaded', () => {
  assert.ok(!/cdn\.tailwindcss\.com/.test(template), 'cdn.tailwindcss.com is still referenced');
});

// Pull the helper functions out of the page and evaluate them on their own.
function extractFunction(name) {
  const start = template.indexOf('function ' + name + '(');
  assert.ok(start !== -1, name + ' not found');
  let depth = 0;
  for (let i = template.indexOf('{', start); i < template.length; i++) {
    if (template[i] === '{') depth++;
    if (template[i] === '}' && --depth === 0) return template.slice(start, i + 1);
  }
  throw new Error('could not find the end of ' + name);
}

const helpers = {};
vm.runInNewContext(
  extractFunction('escHtml') + '\n' + extractFunction('escJsStr') + '\nout.escHtml = escHtml; out.escJsStr = escJsStr;',
  { out: helpers }
);

console.log('\nEscaping helpers');

test('escHtml neutralises markup', () => {
  assert.strictEqual(
    helpers.escHtml('<img src=x onerror="alert(1)"> & O\'Neil'),
    '&lt;img src=x onerror=&quot;alert(1)&quot;&gt; &amp; O&#39;Neil'
  );
  assert.strictEqual(helpers.escHtml(null), '');
  assert.strictEqual(helpers.escHtml(42), '42');
});

test('escHtml(escJsStr()) survives an onclick attribute round trip', () => {
  const name = 'O\'Brien \\ "Large" </script>';
  const attr = helpers.escHtml(helpers.escJsStr(name));
  // What the browser does: decode the attribute, then run the JS string.
  const decoded = attr
    .replace(/&quot;/g, '"').replace(/&#39;/g, "'")
    .replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&');
  assert.ok(!/["]/.test(attr), 'attribute must not contain a raw double quote');
  assert.strictEqual(vm.runInNewContext("'" + decoded + "'"), name);
});

console.log('\n' + (failures ? failures + ' JS test(s) failed.' : 'All JS tests passed.'));
process.exit(failures ? 1 : 0);
