/* Look Ahead on screen, shared by the map (/map) and the driving view (/navigate/{id}): the
 * list of items, and their markers on the map. What to show and say is decided in
 * lookahead.js; this file only draws it.
 */
import { tokenColor } from 'waypoint/map-core';
import { formatDistance } from '/js/nav-engine.js';
import { ahead } from '/js/lookahead.js';

/** "3:40 PM" in the browser's own time zone, from the server's ISO time. */
export function formatEta(iso) {
	const date = iso ? new Date(iso) : null;
	return date && !Number.isNaN(date.getTime()) ? date.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' }) : '';
}

const SEVERITY_BADGES = { warning: ['Warning', 'badge-bad'], notice: ['Heads up', 'badge-warn'] };

/**
 * Fills $list (a <ul class="list">) with one row per item still ahead of alongM, nearest
 * first. Each row is a button; onSelect(item) is called with the item tapped.
 */
export function renderList(list, items, { units = 'imperial', alongM = 0, onSelect = null, showEta = true } = {}) {
	const rows = ahead(items, alongM).map((item) => {
		const row = document.createElement('li');
		const button = document.createElement('button');
		button.type = 'button';
		button.className = 'list-row lookahead-row';
		button.dataset.lookaheadItem = item.id;
		button.dataset.severity = item.severity;

		const tile = Object.assign(document.createElement('span'), { className: 'emoji-tile' });
		tile.setAttribute('aria-hidden', 'true');
		tile.append(Object.assign(document.createElement('span'), { className: 'emoji', textContent: item.icon }));

		const main = Object.assign(document.createElement('span'), { className: 'list-main' });
		const title = Object.assign(document.createElement('span'), { className: 'list-title', textContent: item.title });
		const badge = SEVERITY_BADGES[item.severity];

		if (badge) {
			title.append(' ', Object.assign(document.createElement('span'), { className: `badge ${badge[1]}`, textContent: badge[0] }));
		}

		main.append(title);

		if (item.detail) {
			main.append(Object.assign(document.createElement('span'), { className: 'list-sub', textContent: item.detail }));
		}

		const trail = Object.assign(document.createElement('span'), { className: 'list-trail lookahead-trail nums' });
		trail.append(Object.assign(document.createElement('span'), { className: 'fw-semi', textContent: formatDistance(Math.max(0, item.distanceM), units) }));

		if (showEta && item.eta) {
			trail.append(Object.assign(document.createElement('span'), { className: 'text-sm text-muted', textContent: formatEta(item.eta) }));
		}

		button.append(tile, main, trail);

		if (onSelect) {
			button.addEventListener('click', () => onSelect(item));
		}

		row.append(button);
		return row;
	});

	list.replaceChildren(...rows);
	return rows.length;
}

/**
 * Look Ahead items as circles on the map. Warnings are the largest and red with a heavy ring,
 * notices amber, everything else small and grey, so a glance finds what matters. Put back in
 * the theme's colours whenever the style reloads.
 */
export class LookAheadLayer {
	constructor(map, root, { onPick = null } = {}) {
		this.map = map;
		this.root = root;
		this.items = [];
		this.selected = null;
		this.onPick = onPick;
		map.on('style.load', () => this.install());

		if (map.isStyleLoaded()) {
			this.install();
		}

		map.on('click', 'lookahead-points', (event) => {
			const id = event.features?.[0]?.properties?.id;
			const item = this.items.find((candidate) => candidate.id === id);

			if (item && this.onPick) {
				this.onPick(item);
			}
		});
	}

	setItems(items, alongM = 0) {
		this.items = ahead(items, alongM).filter((item) => item.kind !== 'destination');
		this.map.getSource('lookahead')?.setData(this.data());
	}

	select(id) {
		this.selected = id;
		this.map.getSource('lookahead')?.setData(this.data());
	}

	data() {
		const rank = { warning: 3, notice: 2, info: 1 };

		return {
			type: 'FeatureCollection',
			features: this.items.map((item) => ({
				type: 'Feature',
				properties: { id: item.id, severity: item.severity, rank: rank[item.severity] ?? 1, selected: item.id === this.selected },
				geometry: { type: 'Point', coordinates: [item.lng, item.lat] },
			})),
		};
	}

	install() {
		const map = this.map;
		const color = (token) => tokenColor(token, this.root);
		const bySeverity = (warning, notice, info) => ['match', ['get', 'severity'], 'warning', warning, 'notice', notice, info];

		if (map.getSource('lookahead')) {
			return;
		}

		map.addSource('lookahead', { type: 'geojson', data: this.data() });
		map.addLayer({
			id: 'lookahead-points',
			type: 'circle',
			source: 'lookahead',
			layout: { 'circle-sort-key': ['get', 'rank'] },
			paint: {
				'circle-radius': ['+', bySeverity(9, 7, 4.5), ['case', ['get', 'selected'], 4, 0]],
				'circle-color': bySeverity(color('--bad-600'), color('--warn-500'), color('--ink-500')),
				'circle-stroke-color': color('--surface'),
				'circle-stroke-width': bySeverity(3, 2, 1.5),
				'circle-opacity': bySeverity(1, 1, 0.85),
			},
		});
	}
}
