/**
 * SIP THEORY — Automatic Transparent PNG Ingredient Cutout Splitter
 * Uses offscreen Canvas alpha connected-component detection to split one
 * transparent collage image into separate cropped PNG cutouts in the browser.
 */
(function () {
  const MAX_MASK_DIM = 520;
  const ALPHA_THRESHOLD = 24;
  const MIN_COMPONENT_RATIO = 0.0025; // Ignore tiny specks (< 0.25% of mask pixels)
  const MERGE_DILATION_PX = 4;        // Merge pieces that are almost touching
  const CROP_PADDING_PX = 8;

  function loadImageFromUrl(url) {
    return new Promise((resolve, reject) => {
      const img = new Image();
      img.crossOrigin = 'anonymous';
      img.onload = () => resolve(img);
      img.onerror = () => reject(new Error('Could not load image for splitting.'));
      img.src = url;
    });
  }

  function hasTransparentBackground(imageData, w, h) {
    const data = imageData.data;
    let transparentTotal = 0;
    let transparentBorder = 0;
    let borderTotal = 0;

    for (let y = 0; y < h; y++) {
      for (let x = 0; x < w; x++) {
        const a = data[(y * w + x) * 4 + 3];
        const isTransparent = a < ALPHA_THRESHOLD;
        if (isTransparent) transparentTotal++;
        if (x === 0 || y === 0 || x === w - 1 || y === h - 1) {
          borderTotal++;
          if (isTransparent) transparentBorder++;
        }
      }
    }

    const totalRatio = transparentTotal / (w * h);
    const borderRatio = borderTotal > 0 ? transparentBorder / borderTotal : 0;
    return borderRatio >= 0.35 && totalRatio >= 0.08;
  }

  function dilateMask(mask, w, h, radius) {
    if (radius <= 0) return mask;
    const out = new Uint8Array(w * h);
    for (let y = 0; y < h; y++) {
      const y0 = Math.max(0, y - radius);
      const y1 = Math.min(h - 1, y + radius);
      for (let x = 0; x < w; x++) {
        const idx = y * w + x;
        if (mask[idx]) {
          out[idx] = 1;
          continue;
        }
        let hit = 0;
        const x0 = Math.max(0, x - radius);
        const x1 = Math.min(w - 1, x + radius);
        for (let ny = y0; ny <= y1 && !hit; ny++) {
          const row = ny * w;
          for (let nx = x0; nx <= x1; nx++) {
            if (mask[row + nx]) {
              hit = 1;
              break;
            }
          }
        }
        out[idx] = hit;
      }
    }
    return out;
  }

  function detectObjects(mask, w, h, origData) {
    const visited = new Uint8Array(w * h);
    const queue = new Int32Array(w * h);
    const minArea = Math.max(24, Math.floor(w * h * MIN_COMPONENT_RATIO));
    const components = [];

    for (let i = 0; i < w * h; i++) {
      if (!mask[i] || visited[i]) continue;

      let head = 0;
      let tail = 0;
      queue[tail++] = i;
      visited[i] = 1;

      let minX = w, minY = h, maxX = 0, maxY = 0;
      let area = 0;
      let rSum = 0, gSum = 0, bSum = 0, colorCount = 0;

      while (head < tail) {
        const cur = queue[head++];
        const cx = cur % w;
        const cy = (cur - cx) / w;
        const pIdx = cur * 4;
        const a = origData[pIdx + 3];

        // Only count real opaque pixels for bounds, area & average color
        if (a >= ALPHA_THRESHOLD) {
          area++;
          if (cx < minX) minX = cx;
          if (cx > maxX) maxX = cx;
          if (cy < minY) minY = cy;
          if (cy > maxY) maxY = cy;
          rSum += origData[pIdx];
          gSum += origData[pIdx + 1];
          bSum += origData[pIdx + 2];
          colorCount++;
        }

        // 4-neighbor BFS on dilated mask (merges nearly-touching pieces)
        if (cx > 0) {
          const n = cur - 1;
          if (mask[n] && !visited[n]) { visited[n] = 1; queue[tail++] = n; }
        }
        if (cx + 1 < w) {
          const n = cur + 1;
          if (mask[n] && !visited[n]) { visited[n] = 1; queue[tail++] = n; }
        }
        if (cy > 0) {
          const n = cur - w;
          if (mask[n] && !visited[n]) { visited[n] = 1; queue[tail++] = n; }
        }
        if (cy + 1 < h) {
          const n = cur + w;
          if (mask[n] && !visited[n]) { visited[n] = 1; queue[tail++] = n; }
        }
      }

      if (area >= minArea && maxX >= minX && maxY >= minY) {
        const bw = maxX - minX + 1;
        const bh = maxY - minY + 1;
        components.push({
          minX, minY, maxX, maxY,
          bw, bh,
          area,
          aspect: bw / Math.max(1, bh),
          avgColor: colorCount > 0
            ? [rSum / colorCount, gSum / colorCount, bSum / colorCount]
            : [128, 128, 128],
        });
      }
    }

    components.sort((a, b) => b.area - a.area);
    return components;
  }

  function colorDistance(c1, c2) {
    const dr = c1[0] - c2[0];
    const dg = c1[1] - c2[1];
    const db = c1[2] - c2[2];
    return Math.sqrt(dr * dr + dg * dg + db * db) / 441.67; // 0..1
  }

  function shapeDistance(a, b) {
    return Math.min(1, Math.abs(Math.log((a.aspect || 1) / (b.aspect || 1))));
  }

  function pickDiverseCutouts(cutouts, count) {
    if (cutouts.length <= count) return cutouts.map((_, i) => i);
    const maxArea = cutouts[0].area || 1;
    const picked = [0]; // Always start with the largest object

    while (picked.length < count) {
      let bestIdx = -1;
      let bestScore = -1;
      for (let i = 0; i < cutouts.length; i++) {
        if (picked.includes(i)) continue;
        const sizeScore = cutouts[i].area / maxArea; // 0..1
        let minDiff = Infinity;
        for (const p of picked) {
          const cDiff = colorDistance(cutouts[i].avgColor, cutouts[p].avgColor);
          const sDiff = shapeDistance(cutouts[i], cutouts[p]);
          minDiff = Math.min(minDiff, cDiff * 0.65 + sDiff * 0.35);
        }
        const totalScore = sizeScore * 0.55 + minDiff * 0.45;
        if (totalScore > bestScore) {
          bestScore = totalScore;
          bestIdx = i;
        }
      }
      if (bestIdx === -1) break;
      picked.push(bestIdx);
    }
    return picked;
  }

  function cropComponentToPng(fullCanvas, scaleX, scaleY, comp) {
    const sx = Math.max(0, Math.floor(comp.minX * scaleX) - CROP_PADDING_PX);
    const sy = Math.max(0, Math.floor(comp.minY * scaleY) - CROP_PADDING_PX);
    const sw = Math.min(fullCanvas.width - sx, Math.ceil(comp.bw * scaleX) + CROP_PADDING_PX * 2);
    const sh = Math.min(fullCanvas.height - sy, Math.ceil(comp.bh * scaleY) + CROP_PADDING_PX * 2);

    const out = document.createElement('canvas');
    out.width = Math.max(1, sw);
    out.height = Math.max(1, sh);
    const ctx = out.getContext('2d');
    ctx.drawImage(fullCanvas, sx, sy, sw, sh, 0, 0, out.width, out.height);

    return new Promise((resolve) => {
      out.toBlob((blob) => {
        resolve({
          blob,
          dataUrl: out.toDataURL('image/png'),
          width: out.width,
          height: out.height,
          area: comp.area,
          aspect: comp.aspect,
          avgColor: comp.avgColor,
        });
      }, 'image/png');
    });
  }

  async function splitIngredientsImage(source) {
    let imgUrl = source;
    let revokeUrl = false;
    if (source instanceof File || source instanceof Blob) {
      imgUrl = URL.createObjectURL(source);
      revokeUrl = true;
    }

    try {
      const img = await loadImageFromUrl(imgUrl);
      const natW = img.naturalWidth || img.width;
      const natH = img.naturalHeight || img.height;

      const fullCanvas = document.createElement('canvas');
      fullCanvas.width = natW;
      fullCanvas.height = natH;
      const fullCtx = fullCanvas.getContext('2d');
      fullCtx.drawImage(img, 0, 0);

      const scale = Math.min(1, MAX_MASK_DIM / Math.max(natW, natH));
      const mw = Math.max(1, Math.round(natW * scale));
      const mh = Math.max(1, Math.round(natH * scale));

      const maskCanvas = document.createElement('canvas');
      maskCanvas.width = mw;
      maskCanvas.height = mh;
      const maskCtx = maskCanvas.getContext('2d');
      maskCtx.drawImage(img, 0, 0, mw, mh);
      const imgData = maskCtx.getImageData(0, 0, mw, mh);

      if (!hasTransparentBackground(imgData, mw, mh)) {
        return {
          ok: false,
          warning: 'Background is not transparent. Please upload a transparent PNG or WebP collage image.',
          cutouts: [],
          assigned: [null, null, null, null],
        };
      }

      const rawMask = new Uint8Array(mw * mh);
      const d = imgData.data;
      for (let i = 0; i < mw * mh; i++) {
        if (d[i * 4 + 3] >= ALPHA_THRESHOLD) rawMask[i] = 1;
      }

      const mergedMask = dilateMask(rawMask, mw, mh, MERGE_DILATION_PX);
      const comps = detectObjects(mergedMask, mw, mh, imgData.data);

      const scaleX = natW / mw;
      const scaleY = natH / mh;
      const cutouts = [];
      for (const comp of comps.slice(0, 12)) {
        cutouts.push(await cropComponentToPng(fullCanvas, scaleX, scaleY, comp));
      }

      const picked = pickDiverseCutouts(cutouts, 4);
      const assigned = [
        picked[0] ?? null,
        picked[1] ?? null,
        picked[2] ?? null,
        picked[3] ?? null,
      ];

      let warning = '';
      if (cutouts.length < 3) {
        warning = `Only ${cutouts.length} separate object(s) detected. Empty positions will stay empty — the full image will never be repeated.`;
      }

      return { ok: true, warning, cutouts, assigned };
    } finally {
      if (revokeUrl) URL.revokeObjectURL(imgUrl);
    }
  }

  window.SipIngredientSplitter = { splitIngredientsImage };
})();
