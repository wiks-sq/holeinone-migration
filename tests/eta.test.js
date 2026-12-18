// node tests/eta.test.js : the upload ETA says seconds for under a minute (issue #8).
global.window = { addEventListener(){} }; global.document = { addEventListener(){}, querySelector(){return null;}, querySelectorAll(){return [];}, getElementById(){return null;} };
let etaText;
try { etaText = require('../hole-in-one-migration/assets/admin.js').etaText; } catch (e) { console.error(e.message); process.exit(1); }
const eq = (a, b) => { if (a !== b) { console.error('FAIL', JSON.stringify(a), '!==', JSON.stringify(b)); process.exit(1); } };
eq(etaText(0), ''); eq(etaText(NaN), '');
eq(etaText(1), ', about 5 s left'); eq(etaText(12), ', about 15 s left'); eq(etaText(55), ', about 55 s left'); eq(etaText(59), ', about 1 min left');
eq(etaText(60), ', about 1 min left'); eq(etaText(61), ', about 2 min left'); eq(etaText(600), ', about 10 min left');
console.log('OK eta');
