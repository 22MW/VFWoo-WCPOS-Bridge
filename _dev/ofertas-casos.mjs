// Casos de cálculo de las ofertas, en la caja: node _dev/ofertas-casos.mjs
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
const aqui = new URL('.', import.meta.url);
const calc = createRequire(import.meta.url)(new URL('../assets/js/modules/offers.js', aqui).pathname.replace(/%20/g, ' '));
const { ahora, casos } = JSON.parse(readFileSync(new URL('ofertas-casos.json', aqui), 'utf8'));
let mal = 0;
for (const c of casos) {
	const lineas = c.lineas.map((l) => ({ special: String(l.uf), ...l }));
	const r = calc(c.ofertas.map((o) => ({ from: 0, to: 0, ...o })), lineas, ahora);
	const bruto = lineas.reduce((s, l) => s + Math.floor(l.uf * l.quantity * 100 + 0.5), 0);
	const desc = lineas.map((l, i) => (r[i] ? r[i].discount : 0));
	const cuadra = Object.values(r).every((x) => x.items.reduce((s, y) => s + y.discount, 0) === x.discount);
	const ok = JSON.stringify(desc) === JSON.stringify(c.lineas_descuento) && bruto - desc.reduce((a, b) => a + b, 0) === c.total && cuadra;
	if (!ok) { mal++; }
	console.log(ok ? 'OK   ' : 'FALLA', c.nombre, ok ? '' : JSON.stringify({ desc, bruto }));
}
console.log(`${casos.length - mal} de ${casos.length}`);
process.exit(mal ? 1 : 0);
