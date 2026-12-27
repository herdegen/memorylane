#!/usr/bin/env node
// Icônes du logo (appli, onglet, notifications, télé), dessinées depuis le SVG.
//   cd backend && node scripts/logo-icons.mjs
// Le même dessin vit dans resources/js/Components/LogoMark.vue.
import puppeteer from 'puppeteer';
import { writeFileSync, existsSync } from 'node:fs';

const BACK = `<rect x="18" y="7" width="40" height="40" fill="#7d7f7a" transform="rotate(15 38 27)"/>`;
const FRONT = `<g transform="rotate(-5 32 32)"><path d="M11 11h42v42H11z" fill="#f1efe8" stroke="#17181a" stroke-width="2.2"/><path d="M8 8h17l-17 17z" fill="#f4c93c" stroke="#17181a" stroke-width="1.8" stroke-linejoin="round"/><path d="M56 56h-17l17 -17z" fill="#f4c93c" stroke="#17181a" stroke-width="1.8" stroke-linejoin="round"/><path d="M20.40 23.90Q20.78 23.90 20.91 23.98Q21.03 24.07 21.02 24.44L20.28 38.88Q20.27 39.32 20.18 39.54Q20.10 39.75 19.60 39.75L17.51 39.75Q17.17 39.75 17.08 39.85Q17.00 39.95 17.00 40.29L17.00 41.76Q17.00 42.21 17.11 42.32Q17.23 42.44 17.68 42.44L25.56 42.44Q26.00 42.44 26.17 42.34Q26.34 42.24 26.34 41.79L26.34 40.37Q26.34 39.96 26.23 39.85Q26.11 39.75 25.70 39.75L23.91 39.75Q23.31 39.75 23.20 39.54Q23.08 39.32 23.10 38.79L23.64 26.52Q23.67 25.70 23.70 25.38Q23.74 25.06 23.86 25.06Q24.05 25.06 24.17 25.49Q24.30 25.92 24.42 26.49Q24.54 27.05 24.68 27.48L29.65 42.05Q29.79 42.45 29.96 42.62Q30.12 42.79 30.68 42.79L32.28 42.79Q32.78 42.79 32.93 42.66Q33.08 42.54 33.20 42.17L38.11 27.62Q38.30 27.10 38.42 26.63Q38.55 26.16 38.68 25.87Q38.81 25.58 38.96 25.58Q39.13 25.58 39.14 26.08Q39.15 26.57 39.10 27.29Q39.06 28.02 39.08 28.70L39.42 39.08Q39.43 39.46 39.30 39.61Q39.17 39.75 38.76 39.75L36.91 39.75Q36.49 39.75 36.37 39.86Q36.25 39.97 36.25 40.41L36.25 41.79Q36.25 42.21 36.38 42.32Q36.51 42.44 36.91 42.44L46.41 42.44Q46.83 42.44 46.92 42.29Q47.00 42.15 47.00 41.74L47.00 40.30Q47.00 39.92 46.93 39.83Q46.86 39.75 46.48 39.75L44.31 39.75Q43.93 39.75 43.86 39.63Q43.79 39.52 43.77 39.15L43.22 24.59Q43.21 24.18 43.29 24.04Q43.38 23.90 43.80 23.90L45.56 23.90Q46.05 23.90 46.14 23.79Q46.22 23.67 46.22 23.19L46.22 21.78Q46.22 21.31 46.06 21.26Q45.90 21.21 45.47 21.21L38.07 21.21Q37.60 21.21 37.51 21.30Q37.42 21.39 37.29 21.75L32.79 34.75Q32.61 35.29 32.50 35.56Q32.40 35.83 32.23 35.83Q32.07 35.83 31.97 35.38Q31.87 34.94 31.69 34.38L27.67 22.13Q27.57 21.82 27.51 21.61Q27.46 21.41 27.29 21.31Q27.13 21.21 26.69 21.21L18.61 21.21Q18.26 21.21 18.09 21.25Q17.92 21.28 17.92 21.66L17.92 23.36Q17.92 23.74 18.01 23.82Q18.10 23.90 18.50 23.90L20.40 23.90z" fill="#17181a"/></g>`;
const MONO = `<g transform="rotate(-5 32 32)"><path d="M11 11h42v42H11z" fill="#fff" stroke="#000" stroke-width="2.2"/><path d="M8 8h17l-17 17z" fill="#fff" stroke="#000" stroke-width="1.8" stroke-linejoin="round"/><path d="M56 56h-17l17 -17z" fill="#fff" stroke="#000" stroke-width="1.8" stroke-linejoin="round"/><path d="M20.40 23.90Q20.78 23.90 20.91 23.98Q21.03 24.07 21.02 24.44L20.28 38.88Q20.27 39.32 20.18 39.54Q20.10 39.75 19.60 39.75L17.51 39.75Q17.17 39.75 17.08 39.85Q17.00 39.95 17.00 40.29L17.00 41.76Q17.00 42.21 17.11 42.32Q17.23 42.44 17.68 42.44L25.56 42.44Q26.00 42.44 26.17 42.34Q26.34 42.24 26.34 41.79L26.34 40.37Q26.34 39.96 26.23 39.85Q26.11 39.75 25.70 39.75L23.91 39.75Q23.31 39.75 23.20 39.54Q23.08 39.32 23.10 38.79L23.64 26.52Q23.67 25.70 23.70 25.38Q23.74 25.06 23.86 25.06Q24.05 25.06 24.17 25.49Q24.30 25.92 24.42 26.49Q24.54 27.05 24.68 27.48L29.65 42.05Q29.79 42.45 29.96 42.62Q30.12 42.79 30.68 42.79L32.28 42.79Q32.78 42.79 32.93 42.66Q33.08 42.54 33.20 42.17L38.11 27.62Q38.30 27.10 38.42 26.63Q38.55 26.16 38.68 25.87Q38.81 25.58 38.96 25.58Q39.13 25.58 39.14 26.08Q39.15 26.57 39.10 27.29Q39.06 28.02 39.08 28.70L39.42 39.08Q39.43 39.46 39.30 39.61Q39.17 39.75 38.76 39.75L36.91 39.75Q36.49 39.75 36.37 39.86Q36.25 39.97 36.25 40.41L36.25 41.79Q36.25 42.21 36.38 42.32Q36.51 42.44 36.91 42.44L46.41 42.44Q46.83 42.44 46.92 42.29Q47.00 42.15 47.00 41.74L47.00 40.30Q47.00 39.92 46.93 39.83Q46.86 39.75 46.48 39.75L44.31 39.75Q43.93 39.75 43.86 39.63Q43.79 39.52 43.77 39.15L43.22 24.59Q43.21 24.18 43.29 24.04Q43.38 23.90 43.80 23.90L45.56 23.90Q46.05 23.90 46.14 23.79Q46.22 23.67 46.22 23.19L46.22 21.78Q46.22 21.31 46.06 21.26Q45.90 21.21 45.47 21.21L38.07 21.21Q37.60 21.21 37.51 21.30Q37.42 21.39 37.29 21.75L32.79 34.75Q32.61 35.29 32.50 35.56Q32.40 35.83 32.23 35.83Q32.07 35.83 31.97 35.38Q31.87 34.94 31.69 34.38L27.67 22.13Q27.57 21.82 27.51 21.61Q27.46 21.41 27.29 21.31Q27.13 21.21 26.69 21.21L18.61 21.21Q18.26 21.21 18.09 21.25Q17.92 21.28 17.92 21.66L17.92 23.36Q17.92 23.74 18.01 23.82Q18.10 23.90 18.50 23.90L20.40 23.90z" fill="#000"/></g>`;
const svg = (body, box = 64, extra = '') => `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${box} ${box}">${extra}${body}</svg>`;
// Le dessin, centré dans un carré noir ; `part` = largeur occupée (0 à 1).
const tile = (body, part, radius = 0) => {
  const k = part; const o = 32 * (1 - k);
  return svg(`<g transform="translate(${o} ${o}) scale(${k})">${body}</g>`, 64, `<rect width="64" height="64" rx="${radius}" fill="#17181a"/>`);
};
const full = tile(BACK + FRONT, 0.8);
// Onglet : photo droite et sans fond, la lettre reste nette à 16 px.
const small = tile(FRONT.replace('rotate(-5 32 32)', 'rotate(0)'), 1.12, 12);

writeFileSync('public/icons/icon.svg', tile(BACK + FRONT, 0.8, 14.5));
writeFileSync('public/icons/favicon.svg', small);

const b = await puppeteer.launch({ headless: 'shell', args: ['--no-sandbox'] });
const p = await b.newPage();
const png = async (markup, w, path, h = w) => {
  await p.setViewport({ width: w, height: h, deviceScaleFactor: 1 });
  await p.setContent(`<style>*{margin:0}svg{display:block;width:${w}px;height:${h}px}</style>${markup}`);
  return p.screenshot({ path, omitBackground: true, type: 'png' });
};
await png(full, 192, 'public/icons/icon-192.png');
await png(full, 512, 'public/icons/icon-512.png');
await png(tile(BACK + FRONT, 0.64), 512, 'public/icons/icon-maskable-512.png'); // zone sûre d'Android
await png(full, 180, 'public/icons/apple-touch-icon.png');
// Silhouette blanche : la lettre et les filets sont des trous.
await png(svg(`<rect width="64" height="64" fill="#fff" mask="url(#m)"/>`, 64, `<mask id="m"><rect width="64" height="64" fill="#000"/>${MONO}</mask>`), 96, 'public/icons/badge-96.png');

// favicon.ico : 16, 32 et 48 px (PNG dans un conteneur ICO).
const sizes = [16, 32, 48];
const images = [];
for (const s of sizes) images.push(Buffer.from(await png(small, s)));
const head = Buffer.alloc(6 + 16 * sizes.length);
head.writeUInt16LE(1, 2); head.writeUInt16LE(sizes.length, 4);
let offset = head.length;
sizes.forEach((s, i) => {
  const o = 6 + 16 * i;
  head[o] = s; head[o + 1] = s; head.writeUInt16LE(1, o + 4); head.writeUInt16LE(32, o + 6);
  head.writeUInt32LE(images[i].length, o + 8); head.writeUInt32LE(offset, o + 12); offset += images[i].length;
});
writeFileSync('public/favicon.ico', Buffer.concat([head, ...images]));

// Télévision : prises en compte à la prochaine fabrication de l'APK (tv-app/build.sh).
if (existsSync('../tv-app/res')) {
  for (const [d, s] of [['mdpi', 48], ['hdpi', 72], ['xhdpi', 96], ['xxhdpi', 144], ['xxxhdpi', 192]]) await png(tile(BACK + FRONT, 0.8, 9), s, `../tv-app/res/mipmap-${d}/ic_launcher.png`);
}
await b.close();
console.log('Icônes écrites.');
