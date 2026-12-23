// Forme du tirage selon l'année de la photo. Sans date : aucun bord.
//   mount  : carte-photo sur carton      deckle : bord dentelé, coins collés
//   border : bord blanc, année en marge  round  : tirage couleur, coins ronds
//   plain  : photo numérique, plein cadre
export function printEra(date) {
  const year = Number(String(date ?? '').slice(0, 4));
  if (!year) return 'plain';
  if (year < 1925) return 'mount';
  if (year < 1963) return 'deckle';
  if (year < 1976) return 'border';
  if (year < 2005) return 'round';
  return 'plain';
}

// Un scan garde souvent le bord ou le carton du tirage d'origine : lui en
// ajouter un second ferait faux. On regarde si le pourtour de l'image est
// uni sur au moins trois côtés. Image illisible par le canvas : on dit non.
export function hasOwnBorder(img) {
  const N = 48;
  try {
    const canvas = document.createElement('canvas');
    canvas.width = N;
    canvas.height = N;
    const ctx = canvas.getContext('2d', { willReadFrequently: true });
    ctx.drawImage(img, 0, 0, N, N);
    const px = ctx.getImageData(0, 0, N, N).data;
    const lum = (x, y) => { const i = (y * N + x) * 4; return (px[i] * 3 + px[i + 1] * 6 + px[i + 2]) / 10; };
    const side = (at) => {
      const v = [];
      for (let k = 4; k < N - 4; k++) v.push(at(k));
      const mean = v.reduce((a, b) => a + b, 0) / v.length;
      return { mean, spread: Math.sqrt(v.reduce((a, b) => a + (b - mean) ** 2, 0) / v.length) };
    };
    const sides = [side((k) => lum(k, 1)), side((k) => lum(k, N - 2)), side((k) => lum(1, k)), side((k) => lum(N - 2, k))];
    const flat = sides.filter((s) => s.spread < 9 && s.mean > 90);
    return flat.length >= 3 && Math.max(...flat.map((s) => s.mean)) - Math.min(...flat.map((s) => s.mean)) < 30;
  } catch {
    return false;
  }
}
