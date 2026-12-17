/* The vehicle icon in the browser: the symbols in views/partials/vehicle-icons.php, drawn in
 * the vehicle's color (keel.css .vehicle-icon[data-color] holds the paints).
 *
 *   iconSvg('vi-rv', 'red')            an <svg> using the symbol, for a page or a marker
 *   createPuck('vi-rv', 'red')         the driving view's puck: icon + accuracy halo
 *   standaloneSvg('vi-rv', 'red', el)  the same drawing as a self-contained SVG string, with its
 *                                      colors resolved, for places a <use> can't reach (a 3D
 *                                      billboard is an image)
 */

const SVG = 'http://www.w3.org/2000/svg';

/** An <svg class="vehicle-icon"> showing $symbol in $color. */
export function iconSvg(symbol, color = 'brand', className = '') {
	const svg = document.createElementNS(SVG, 'svg');
	svg.setAttribute('class', `vehicle-icon ${className}`.trim());
	// 0 0 48 48, not the symbol's own -24 -24 48 48: a <use> puts the symbol's corner at the
	// origin, so a centred box here would draw the vehicle half its size down and to the right.
	svg.setAttribute('viewBox', '0 0 48 48');
	svg.setAttribute('aria-hidden', 'true');
	svg.setAttribute('focusable', 'false');
	svg.dataset.color = color;
	const use = document.createElementNS(SVG, 'use');
	use.setAttribute('href', `#${symbol}`);
	svg.append(use);

	return svg;
}

/**
 * The driving view's marker element: a soft accuracy halo under the icon. navigate.js sizes
 * the halo (--halo, in px) and sets data-poor / data-gps on it.
 */
export function createPuck(symbol, color = 'brand', type = 'car') {
	const element = document.createElement('div');
	element.className = 'nav-puck';
	element.dataset.type = type;
	const halo = document.createElement('div');
	halo.className = 'nav-puck-halo';
	element.append(halo, iconSvg(symbol, color, 'nav-puck-icon'));

	return element;
}

/**
 * $symbol as a standalone SVG document string, sized $size px, with the paint and outline of
 * $color as they are under $root (so the theme's brand color is the one on screen).
 */
export function standaloneSvg(symbol, color = 'brand', root = document.body, size = 64) {
	const source = document.getElementById(symbol) ?? document.getElementById('vi-arrow');

	if (!source) {
		return null;
	}

	const probe = iconSvg(symbol, color);
	probe.style.position = 'absolute';
	probe.style.inlineSize = '0';
	root.append(probe);
	const style = getComputedStyle(probe);
	const body = style.getPropertyValue('--vi-body').trim() || '#0f8fae';
	const edge = style.getPropertyValue('--vi-edge').trim() || '#ffffff';
	probe.remove();

	return `<svg xmlns="${SVG}" width="${size}" height="${size}" viewBox="-24 -24 48 48" style="--vi-body:${body};--vi-edge:${edge}">${source.innerHTML}</svg>`;
}

/** standaloneSvg() as a data: URL. */
export function iconDataUrl(symbol, color, root, size) {
	const markup = standaloneSvg(symbol, color, root, size);
	return markup ? `data:image/svg+xml;charset=utf-8,${encodeURIComponent(markup)}` : null;
}
