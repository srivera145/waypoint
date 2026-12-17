/* The 3D route view: the routes on terrain, linked to the elevation profile, with a Journey
 * flyover. Loaded only when the user taps 3D (map.js and saved-route.js import it on that
 * tap); importing it imports Cesium, vendored in public_html/vendor/cesium@1.147.0.
 *
 * What it draws on comes from GET /api/map/3d:
 *   - With a Cesium ion token: Cesium World Terrain, and ion imagery (Bing Maps Aerial unless
 *     CESIUM_ION_IMAGERY_ASSET_ID says otherwise). Nothing from Waypoint's own basemap is
 *     drawn over ion imagery: Bing's terms forbid mixing it with other maps.
 *   - Without one, or when ion refuses it: a smooth globe ("Terrain unavailable") with
 *     Waypoint's own basemap draped on it, each imagery tile drawn by a hidden MapLibre map
 *     from the same .pmtiles archive the 2D map reads. No basemap installed: Cesium's bundled
 *     Natural Earth image.
 *
 * Phones: Cesium renders only when something changes (requestRenderMode), small screens ask
 * for coarser terrain and keep fewer tiles, and destroy() lets go of both WebGL contexts.
 * Nothing here sends anything to Waypoint's server beyond the basemap byte ranges the 2D map
 * already reads.
 */
import * as Cesium from 'cesium';
import * as maplibregl from 'maplibre-gl';
import { ATTRIBUTION, basemapStyle, currentTheme, registerArchive, tokenColor } from 'waypoint/map-core';
import { formatDistance } from '/js/nav-engine.js';
import { RouteLine, easeInOut, formatElevation, formatGrade, journeyRange, journeySeconds, readProfile, turnToward } from '/js/route-geometry.js';
import { iconDataUrl } from '/js/vehicle-icon.js';

const reducedMotion = () => matchMedia('(prefers-reduced-motion: reduce)').matches;

/** A phone, or a device with few cores: coarser terrain, fewer cached tiles, no MSAA. */
const isSmallDevice = () => matchMedia('(max-width: 48rem)').matches || (navigator.hardwareConcurrency ?? 8) <= 4;

function loadCesiumCss() {
	if (document.querySelector('style[data-cesium-css]')) {
		return;
	}

	// Into app.base, as map-assets.php does for MapLibre's: unlayered, it would outrank Deck.
	const style = document.createElement('style');
	style.dataset.cesiumCss = '';
	style.textContent = `@import url("${Cesium.buildModuleUrl('Widgets/widgets.css')}") layer(app.base);`;
	document.head.append(style);
}

/* --- Waypoint's basemap as Cesium imagery --------------------------------------------- */

const TILE = 512;
const MARGIN = 128;

/**
 * Draws Web Mercator tiles of the basemap with a MapLibre map nobody sees: it jumps to each
 * tile, waits until everything is drawn, and copies the middle of its canvas. The margin
 * round the copied square means labels near a tile's edge are placed as on its neighbours,
 * so they join up. One tile at a time; newest requests are not reordered.
 */
class BasemapRenderer {
	constructor(tilesUrl, theme) {
		this.url = new URL(tilesUrl, location.href).href;
		registerArchive(this.url);
		this.holder = document.createElement('div');
		this.holder.setAttribute('aria-hidden', 'true');
		Object.assign(this.holder.style, { position: 'fixed', left: '-10000px', top: '0', width: `${TILE + 2 * MARGIN}px`, height: `${TILE + 2 * MARGIN}px`, pointerEvents: 'none' });
		document.body.append(this.holder);

		this.theme = theme;
		this.map = new maplibregl.Map({
			container: this.holder,
			style: basemapStyle(this.url, theme),
			interactive: false,
			attributionControl: false,
			pixelRatio: 1,
			fadeDuration: 0,
			center: [0, 0],
			zoom: 0,
			canvasContextAttributes: { preserveDrawingBuffer: true, antialias: false },
		});
		this.loaded = new Promise((resolve) => this.map.once('load', resolve));
		this.queue = Promise.resolve();
		this.pending = 0;
		this.destroyed = false;
		this.stats = { tiles: 0, ms: 0 };
		this.levelCap = Infinity;
	}

	setTheme(theme) {
		if (theme !== this.theme) {
			this.theme = theme;
			this.loaded = new Promise((resolve) => this.map.once('style.load', resolve));
			this.map.setStyle(basemapStyle(this.url, theme), { diff: false });
		}
	}

	/** The tile's image, or null if it could not be drawn in time. */
	render(x, y, level, isWanted) {
		this.pending++;

		const job = this.queue.then(async () => {
			if (this.destroyed || !isWanted()) {
				return null;
			}

			await this.loaded;
			const started = performance.now();
			const n = 2 ** level;
			const lng = ((x + 0.5) / n) * 360 - 180;
			const lat = (Math.atan(Math.sinh(Math.PI * (1 - (2 * (y + 0.5)) / n))) * 180) / Math.PI;
			const drawn = new Promise((resolve) => {
				const timer = setTimeout(resolve, 8000);
				this.map.once('idle', () => {
					clearTimeout(timer);
					resolve();
				});
			});
			this.map.jumpTo({ center: [lng, lat], zoom: level });
			this.map.triggerRepaint();
			await drawn;

			if (this.destroyed) {
				return null;
			}

			const canvas = document.createElement('canvas');
			canvas.width = canvas.height = TILE;
			canvas.getContext('2d').drawImage(this.map.getCanvas(), MARGIN, MARGIN, TILE, TILE, 0, 0, TILE, TILE);
			this.stats.tiles++;
			this.stats.ms += performance.now() - started;

			return canvas;
		});

		this.queue = job.catch(() => null).finally(() => {
			this.pending--;
		});

		return job;
	}

	destroy() {
		this.destroyed = true;
		this.map.remove();
		this.holder.remove();
	}
}

/** Cesium's ImageryProvider interface over a BasemapRenderer. */
class BasemapImageryProvider {
	constructor(renderer, onTile) {
		this.renderer = renderer;
		this.onTile = onTile;
		this.tilingScheme = new Cesium.WebMercatorTilingScheme();
		this.rectangle = this.tilingScheme.rectangle;
		this.tileWidth = TILE;
		this.tileHeight = TILE;
		this.minimumLevel = 0;
		this.maximumLevel = 16;
		this.tileDiscardPolicy = undefined;
		this.errorEvent = new Cesium.Event();
		this.credit = new Cesium.Credit(ATTRIBUTION, true);
		this.hasAlphaChannel = false;
		this.proxy = undefined;
		this.ready = true;
	}

	getTileCredits() {
		return undefined;
	}

	requestImage(x, y, level, request) {
		// Cesium asks again on a later frame; a short queue keeps tiles that are still wanted
		// first. Above levelCap (set during Journey) it shows the parent tile, upsampled.
		if (this.renderer.pending >= 6 || level > this.renderer.levelCap) {
			return undefined;
		}

		const wanted = () => request?.state !== Cesium.RequestState.CANCELLED;

		return this.renderer.render(x, y, level, wanted).then((canvas) => {
			this.onTile();

			if (canvas === null) {
				throw new Error('The basemap tile was not drawn.');
			}

			return canvas;
		});
	}

	pickFeatures() {
		return undefined;
	}
}

/* --- The view ----------------------------------------------------------------------- */

const ROUTE_WIDTH = { selected: 7, selectedCasing: 11, alternate: 4, alternateCasing: 7 };
const LOOKAHEAD_STYLE = {
	warning: { size: 18, outline: 3, token: '--bad-600', alpha: 1 },
	notice: { size: 14, outline: 2, token: '--warn-500', alpha: 1 },
	info: { size: 9, outline: 1.5, token: '--ink-500', alpha: 0.85 },
};

/**
 * The Cesium viewer and everything drawn in it. start() resolves once it is drawing, or
 * rejects when this browser cannot draw 3D (no WebGL). Options:
 *   container         the element the canvas goes in
 *   config            the /api/map/3d answer
 *   root              where Deck colour tokens are read (the screen element)
 *   creditContainer   where Cesium puts its logo and data attribution (must stay visible)
 *   units             'imperial' or 'metric'
 *   insets()          {top, bottom} pixels of the canvas that the page covers (panel, sheet)
 *   onPickRoute(index, share)   a route line was tapped, share = how far along it, 0 to 1
 *   onPickLookAhead(item)
 *   onTerrain({available, reason})  once it is known whether terrain is drawn
 */
export class RouteView {
	constructor({ container, config, root, creditContainer, units = 'imperial', insets = () => ({ top: 0, bottom: 0 }), onPickRoute = null, onPickLookAhead = null, onTerrain = null, vehicle = null }) {
		this.container = container;
		/** {icon, icon_color}: the vehicle's icon, which rides the Journey and marks the profile reading. */
		this.vehicle = vehicle?.icon ? vehicle : null;
		this.vehicleEntity = null;
		this.config = config ?? {};
		this.root = root;
		this.creditContainer = creditContainer;
		this.units = units;
		this.insets = insets;
		this.onPickRoute = onPickRoute;
		this.onPickLookAhead = onPickLookAhead;
		this.onTerrain = onTerrain;

		this.lines = [];
		this.selected = 0;
		this.routeEntities = [];
		this.endEntities = [];
		this.lookEntities = [];
		this.lookItems = [];
		this.lookSelected = null;
		this.profile = null;
		this.marker = null;
		this.terrain = false;
		this.journey = null;
		this.renderer = null;
		this.basemapLayer = null;
		this.destroyed = false;
	}

	async start() {
		const small = isSmallDevice();
		const ion = this.config.ion ?? null;
		let terrainProvider = new Cesium.EllipsoidTerrainProvider();
		let reason = ion ? null : 'no_token';

		if (ion) {
			Cesium.Ion.defaultAccessToken = ion.token;

			try {
				terrainProvider = await Cesium.CesiumTerrainProvider.fromIonAssetId(ion.terrain_asset_id ?? 1);
				this.terrain = true;
			} catch (error) {
				reason = 'ion_refused';
			}
		}

		if (this.destroyed) {
			return;
		}

		this.viewer = new Cesium.Viewer(this.container, {
			animation: false,
			timeline: false,
			baseLayerPicker: false,
			baseLayer: false,
			geocoder: false,
			homeButton: false,
			sceneModePicker: false,
			navigationHelpButton: false,
			fullscreenButton: false,
			infoBox: false,
			selectionIndicator: false,
			projectionPicker: false,
			vrButton: false,
			scene3DOnly: true,
			skyBox: false,
			shouldAnimate: false,
			requestRenderMode: true,
			maximumRenderTimeChange: Infinity,
			msaaSamples: small ? 1 : 4,
			useBrowserRecommendedResolution: true,
			terrainProvider,
			creditContainer: this.creditContainer,
		});

		const scene = this.viewer.scene;
		const globe = scene.globe;
		globe.maximumScreenSpaceError = small ? 4 : 2;
		globe.tileCacheSize = small ? 60 : 100;
		globe.preloadSiblings = false;
		globe.depthTestAgainstTerrain = this.terrain;
		globe.baseColor = Cesium.Color.fromCssColorString(tokenColor('--bg-sunken', this.root));
		scene.highDynamicRange = false;
		scene.postProcessStages.fxaa.enabled = false;
		if (scene.sun) scene.sun.show = false;
		if (scene.moon) scene.moon.show = false;
		// The Journey buttons and the 2D / 3D switch sit above the credit (keel.css), however
		// many lines Cesium's credits take, so nothing ever covers them.
		if (this.creditContainer && this.root) {
			this.creditWatch = new ResizeObserver(() => {
				this.root.style.setProperty('--map-3d-credit-h', `${Math.ceil(this.creditContainer.getBoundingClientRect().height)}px`);
			});
			this.creditWatch.observe(this.creditContainer);
		}

		this.addImagery(ion, () => {
			// ion imagery was refused: the basemap instead, which ion's terms then do not touch.
			reason ??= 'ion_refused';
			this.addBasemap();
		});

		this.onTerrain?.({ available: this.terrain, reason });

		this.themeWatch = new MutationObserver(() => this.restyle());
		this.themeWatch.observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });
		this.themeQuery = matchMedia('(prefers-color-scheme: dark)');
		this.themeListener = () => this.restyle();
		this.themeQuery.addEventListener('change', this.themeListener);

		// The camera's frustum only takes the canvas's shape on the first frame; fits wait for it.
		this.firstFrame = new Promise((resolve) => {
			const remove = scene.postRender.addEventListener(() => {
				remove();
				this.rendered = true;
				resolve();
			});
		});
		scene.requestRender();

		this.handler = new Cesium.ScreenSpaceEventHandler(scene.canvas);
		this.handler.setInputAction((event) => this.pick(event.position), Cesium.ScreenSpaceEventType.LEFT_CLICK);
		this.handler.setInputAction((event) => this.hover(event.endPosition), Cesium.ScreenSpaceEventType.MOUSE_MOVE);
	}

	addImagery(ion, onRefused) {
		const layers = this.viewer.imageryLayers;

		if (ion && this.terrain) {
			const layer = ion.imagery_asset_id
				? Cesium.ImageryLayer.fromProviderAsync(Cesium.IonImageryProvider.fromAssetId(ion.imagery_asset_id))
				: Cesium.ImageryLayer.fromWorldImagery();
			layer.errorEvent.addEventListener(() => {
				layers.remove(layer);
				onRefused();
			});
			layers.add(layer);
			return;
		}

		this.addBasemap();
	}

	addBasemap() {
		if (this.destroyed || this.basemapLayer) {
			return;
		}

		const tilesUrl = this.config.tiles_url;

		if (!tilesUrl || !window.pmtiles) {
			const natural = Cesium.ImageryLayer.fromProviderAsync(Cesium.TileMapServiceImageryProvider.fromUrl(Cesium.buildModuleUrl('Assets/Textures/NaturalEarthII')));
			this.basemapLayer = natural;
			this.viewer.imageryLayers.add(natural);
			return;
		}

		this.renderer ??= new BasemapRenderer(tilesUrl, currentTheme());
		this.basemapLayer = new Cesium.ImageryLayer(new BasemapImageryProvider(this.renderer, () => this.requestRender()));
		this.viewer.imageryLayers.add(this.basemapLayer);
	}

	/** A theme change: the draped basemap in the new flavour, and every colour put back. */
	restyle() {
		if (this.destroyed) {
			return;
		}

		if (this.renderer && this.basemapLayer) {
			this.renderer.setTheme(currentTheme());
			this.viewer.imageryLayers.remove(this.basemapLayer);
			this.basemapLayer = null;
			this.addBasemap();
		}

		this.viewer.scene.globe.baseColor = Cesium.Color.fromCssColorString(tokenColor('--bg-sunken', this.root));
		this.drawRoutes();
		this.setEnds(this.ends?.origin ?? null, this.ends?.destination ?? null);
		this.setLookAhead(this.lookItems);
		this.redrawMarker();
	}

	requestRender() {
		this.viewer?.scene.requestRender();
	}

	color(token, alpha = 1) {
		return Cesium.Color.fromCssColorString(tokenColor(token, this.root)).withAlpha(alpha);
	}

	/* --- Routes ---------------------------------------------------------------------- */

	/** @param {Array<Array<[number, number]>>} routes each route's [lng, lat] coordinates */
	setRoutes(routes, selected = 0) {
		this.lines = routes.map((coordinates) => new RouteLine(coordinates));
		this.selected = selected;
		this.hideMarker();
		this.drawRoutes();
	}

	select(index) {
		this.selected = index;
		this.hideMarker();
		this.drawRoutes();
	}

	drawRoutes() {
		const entities = this.viewer.entities;
		this.routeEntities.flat().forEach((entity) => entities.remove(entity));
		const colors = { route: this.color('--brand'), alternate: this.color('--ink-400', 0.9), casing: this.color('--surface') };

		this.routeEntities = this.lines.map((line, index) => {
			if (line.coordinates.length < 2) {
				return [];
			}

			const selected = index === this.selected;
			const positions = Cesium.Cartesian3.fromDegreesArray(line.coordinates.flat());
			const base = selected ? 2 : 0;
			const meta = { kind: 'route', index };
			const casing = entities.add({ polyline: { positions, clampToGround: true, width: selected ? ROUTE_WIDTH.selectedCasing : ROUTE_WIDTH.alternateCasing, material: colors.casing, zIndex: base } });
			const stroke = entities.add({ polyline: { positions, clampToGround: true, width: selected ? ROUTE_WIDTH.selected : ROUTE_WIDTH.alternate, material: selected ? colors.route : colors.alternate, zIndex: base + 1 } });
			casing.waypoint = meta;
			stroke.waypoint = meta;

			return [casing, stroke];
		});

		this.requestRender();
	}

	/** @param {{lng: number, lat: number}|null} origin @param {{lng: number, lat: number}|null} destination */
	setEnds(origin, destination) {
		const entities = this.viewer.entities;
		this.ends = { origin, destination };
		this.endEntities.forEach((entity) => entities.remove(entity));
		const point = (place, kind) => entities.add({
			position: Cesium.Cartesian3.fromDegrees(place.lng, place.lat),
			point: {
				pixelSize: kind === 'destination' ? 16 : 13,
				color: kind === 'destination' ? this.color('--brand') : this.color('--surface'),
				outlineColor: kind === 'destination' ? this.color('--surface') : this.color('--text'),
				outlineWidth: 3,
				heightReference: Cesium.HeightReference.CLAMP_TO_GROUND,
				disableDepthTestDistance: Number.POSITIVE_INFINITY,
			},
		});

		this.endEntities = [origin && point(origin, 'origin'), destination && point(destination, 'destination')].filter(Boolean);
		this.requestRender();
	}

	/* --- Look Ahead ------------------------------------------------------------------ */

	/** Warnings largest and red with a heavy ring, notices amber, the rest small and grey, as on the 2D map. */
	setLookAhead(items) {
		const entities = this.viewer.entities;
		this.lookItems = (items ?? []).filter((item) => item.kind !== 'destination' && Number.isFinite(item.lat) && Number.isFinite(item.lng));
		this.lookEntities.forEach((entity) => entities.remove(entity));
		const rank = { info: 1, notice: 2, warning: 3 };
		const ordered = [...this.lookItems].sort((a, b) => (rank[a.severity] ?? 1) - (rank[b.severity] ?? 1));

		this.lookEntities = ordered.map((item) => {
			const style = LOOKAHEAD_STYLE[item.severity] ?? LOOKAHEAD_STYLE.info;
			const entity = entities.add({
				position: Cesium.Cartesian3.fromDegrees(item.lng, item.lat),
				point: {
					pixelSize: style.size + (item.id === this.lookSelected ? 6 : 0),
					color: this.color(style.token, style.alpha),
					outlineColor: this.color('--surface'),
					outlineWidth: style.outline,
					heightReference: Cesium.HeightReference.CLAMP_TO_GROUND,
					disableDepthTestDistance: Number.POSITIVE_INFINITY,
				},
			});
			entity.waypoint = { kind: 'lookahead', item };
			return entity;
		});

		this.requestRender();
	}

	selectLookAhead(item) {
		this.lookSelected = item.id;
		this.setLookAhead(this.lookItems);
		const target = Cesium.Cartesian3.fromDegrees(item.lng, item.lat, this.groundHeight(item.lng, item.lat));
		this.viewer.camera.flyToBoundingSphere(new Cesium.BoundingSphere(target, 600), {
			offset: new Cesium.HeadingPitchRange(this.viewer.camera.heading, Cesium.Math.toRadians(-40), 5000),
			duration: reducedMotion() ? 0 : 1.2,
		});
	}

	/* --- The profile marker ------------------------------------------------------------ */

	/** The selected route's [distance_m, height_m] profile, for the marker's readings and the Journey's heights. */
	setProfile(profile) {
		this.profile = Array.isArray(profile) && profile.length > 1 ? profile : null;
		this.hideMarker();
	}

	/** What the profile says share of the way along: {distanceM, heightM, gradePct}, or null. */
	reading(share) {
		return this.profile ? readProfile(this.profile, share) : null;
	}

	/** "6,120 ft · 5.8% up", the words on the marker and under the profile. */
	describe(reading) {
		return reading ? `${formatElevation(reading.heightM, this.units)} · ${formatGrade(reading.gradePct)}` : '';
	}

	/** The marker share of the way along the selected route, with the profile's height and grade. */
	showMarker(share) {
		const line = this.lines[this.selected];

		if (!line || line.total === 0) {
			return null;
		}

		this.markerShare = Math.min(1, Math.max(0, share));
		const [lng, lat] = line.pointAt(this.markerShare * line.total);
		const reading = this.reading(this.markerShare);
		const position = Cesium.Cartesian3.fromDegrees(lng, lat);

		if (!this.marker) {
			this.marker = this.viewer.entities.add({
				position,
				// The vehicle's own icon where it is known, pointing along the route; else a dot.
				...(this.vehicle ? { billboard: this.vehicleBillboard() } : { point: { pixelSize: 14, heightReference: Cesium.HeightReference.CLAMP_TO_GROUND, disableDepthTestDistance: Number.POSITIVE_INFINITY } }),
				label: {
					font: '600 14px system-ui, sans-serif',
					showBackground: true,
					backgroundPadding: new Cesium.Cartesian2(8, 5),
					pixelOffset: new Cesium.Cartesian2(0, -22),
					verticalOrigin: Cesium.VerticalOrigin.BOTTOM,
					heightReference: Cesium.HeightReference.CLAMP_TO_GROUND,
					disableDepthTestDistance: Number.POSITIVE_INFINITY,
				},
			});
			this.styleMarker();
		}

		this.marker.position = position;

		if (this.marker.billboard) {
			this.marker.billboard.alignedAxis = this.headingAxis(position, line.bearingAt(this.markerShare * line.total, 40));
		}

		this.marker.label.text = this.describe(reading);
		this.marker.label.show = reading !== null;
		this.marker.show = true;
		this.requestRender();

		return reading;
	}

	/**
	 * A billboard of the vehicle's icon (vehicle-icon.js, in the colors on screen now), lying on
	 * the ground and turned by its alignedAxis (headingAxis) to point the way it goes.
	 */
	vehicleBillboard() {
		return {
			image: iconDataUrl(this.vehicle.icon, this.vehicle.icon_color ?? 'brand', this.root, 96),
			width: 46,
			height: 46,
			heightReference: Cesium.HeightReference.CLAMP_TO_GROUND,
			disableDepthTestDistance: Number.POSITIVE_INFINITY,
		};
	}

	/** The world direction of a compass bearing at a position: a billboard's "up" points along it. */
	headingAxis(position, bearing) {
		if (!Number.isFinite(bearing)) {
			return Cesium.Cartesian3.ZERO;
		}

		const frame = Cesium.Transforms.eastNorthUpToFixedFrame(position);
		const radians = Cesium.Math.toRadians(bearing);
		const axis = Cesium.Matrix4.multiplyByPointAsVector(frame, new Cesium.Cartesian3(Math.sin(radians), Math.cos(radians), 0), new Cesium.Cartesian3());

		return Cesium.Cartesian3.normalize(axis, axis);
	}

	/** The vehicle on the Journey: where the flyover is, facing along the route. */
	placeVehicle(lng, lat, height, bearing) {
		if (!this.vehicle) {
			return;
		}

		const position = Cesium.Cartesian3.fromDegrees(lng, lat, height);

		if (!this.vehicleEntity) {
			this.vehicleEntity = this.viewer.entities.add({ position, billboard: { ...this.vehicleBillboard(), heightReference: Cesium.HeightReference.NONE } });
		}

		this.vehicleEntity.position = position;
		this.vehicleEntity.billboard.alignedAxis = this.headingAxis(position, bearing);
		this.vehicleEntity.show = true;
	}

	hideVehicle() {
		if (this.vehicleEntity) {
			this.vehicleEntity.show = false;
			this.requestRender();
		}
	}

	styleMarker() {
		if (this.marker.billboard) {
			this.marker.billboard.image = this.vehicleBillboard().image;
		} else {
			this.marker.point.color = this.color('--brand');
			this.marker.point.outlineColor = this.color('--surface');
			this.marker.point.outlineWidth = 3;
		}

		if (this.vehicleEntity) {
			this.vehicleEntity.billboard.image = this.vehicleBillboard().image;
		}

		this.marker.label.fillColor = this.color('--text');
		this.marker.label.backgroundColor = this.color('--surface', 0.92);
	}

	redrawMarker() {
		if (this.marker) {
			this.styleMarker();
			this.requestRender();
		}
	}

	hideMarker() {
		if (this.marker) {
			this.marker.show = false;
			this.requestRender();
		}
	}

	/* --- Taps ------------------------------------------------------------------------ */

	/** The [lng, lat] on the ground under a screen point, or null (sky). */
	groundAt(position) {
		const scene = this.viewer.scene;
		const ray = scene.camera.getPickRay(position);
		const cartesian = ray ? scene.globe.pick(ray, scene) : undefined;

		if (!cartesian) {
			return null;
		}

		const carto = Cesium.Cartographic.fromCartesian(cartesian);
		return [Cesium.Math.toDegrees(carto.longitude), Cesium.Math.toDegrees(carto.latitude)];
	}

	/** The ground's height there if its tile is loaded, else the profile's, else the ellipsoid. */
	groundHeight(lng, lat, share = null) {
		const height = this.viewer.scene.globe.getHeight(Cesium.Cartographic.fromDegrees(lng, lat));

		if (height !== undefined) {
			return height;
		}

		return this.terrain && share !== null && this.profile ? readProfile(this.profile, share).heightM : 0;
	}

	/**
	 * A fingertip anywhere near a line picks it. Where lines overlap the nearest wins, and on a
	 * stretch they share the selected route stays selected (the 2D map's rule, RouteLayers.pick).
	 */
	pick(position) {
		if (this.journey) {
			return;
		}

		const hits = this.viewer.scene.drillPick(position, 8, 28, 28).map((hit) => hit?.id?.waypoint).filter(Boolean);
		const look = hits.find((hit) => hit.kind === 'lookahead');

		if (look) {
			this.onPickLookAhead?.(look.item);
			return;
		}

		const indices = [...new Set(hits.filter((hit) => hit.kind === 'route').map((hit) => hit.index))];
		const ground = indices.length > 0 ? this.groundAt(position) : null;

		if (ground === null) {
			return;
		}

		let best = null;

		for (const index of indices) {
			const near = this.lines[index].nearest(ground);

			if (best === null || near.offM < best.offM - 15 || (Math.abs(near.offM - best.offM) <= 15 && index === this.selected)) {
				best = { index, ...near };
			}
		}

		const line = this.lines[best.index];
		this.onPickRoute?.(best.index, line.total > 0 ? best.alongM / line.total : 0);
	}

	hover(position) {
		const now = performance.now();

		if (this.journey || now - (this.lastHover ?? 0) < 120) {
			return;
		}

		this.lastHover = now;
		const hit = this.viewer.scene.pick(position, 20, 20)?.id?.waypoint;
		this.viewer.scene.canvas.style.cursor = hit ? 'pointer' : '';
	}

	/* --- The camera ------------------------------------------------------------------ */

	/** Every point to frame: the selected route, else the ends. */
	framePoints() {
		const line = this.lines[this.selected];
		const coordinates = line && line.coordinates.length > 1
			? line.coordinates
			: [this.ends?.origin, this.ends?.destination].filter(Boolean).map((place) => [place.lng, place.lat]);
		const step = Math.max(1, Math.floor(coordinates.length / 200));
		const heights = this.terrain && this.profile ? this.profile.map(([, height]) => height) : [0];
		const height = heights.reduce((sum, value) => sum + value, 0) / heights.length;

		return coordinates.filter((_, index) => index % step === 0 || index === coordinates.length - 1).map(([lng, lat]) => Cesium.Cartesian3.fromDegrees(lng, lat, height));
	}

	/**
	 * The screen box (CSS pixels on the canvas) the points fill from the camera as it is now,
	 * or null. Projected here with the camera's own matrices: Cesium's SceneTransforms uses the
	 * last frame drawn, not a camera moved since.
	 */
	screenBox(points) {
		const camera = this.viewer.camera;
		const canvas = this.viewer.scene.canvas;
		const width = canvas.clientWidth || 1;
		const height = canvas.clientHeight || 1;
		camera.frustum.aspectRatio = width / height;
		const viewProjection = Cesium.Matrix4.multiply(camera.frustum.projectionMatrix, camera.viewMatrix, new Cesium.Matrix4());
		const clip = new Cesium.Cartesian4();
		let box = null;

		for (const point of points) {
			Cesium.Matrix4.multiplyByVector(viewProjection, new Cesium.Cartesian4(point.x, point.y, point.z, 1), clip);
			const at = clip.w > 0 ? { x: ((clip.x / clip.w + 1) / 2) * width, y: ((1 - clip.y / clip.w) / 2) * height } : null;

			if (!at) {
				return null; // behind the camera: too close to judge
			}

			box = box === null
				? { minX: at.x, maxX: at.x, minY: at.y, maxY: at.y }
				: { minX: Math.min(box.minX, at.x), maxX: Math.max(box.maxX, at.x), minY: Math.min(box.minY, at.y), maxY: Math.max(box.maxY, at.y) };
		}

		return box;
	}

	/**
	 * Tilted about 45 degrees, north up, the selected route filling the part of the canvas the
	 * page leaves uncovered (the search panel and sheet float over a phone's map). A bounding
	 * sphere is far too cautious for a long thin route seen at a tilt, so the distance is fitted
	 * on screen: project, compare with the room there is, scale, a few times over.
	 */
	frame({ animate = true } = {}) {
		const points = this.framePoints();

		if (points.length === 0) {
			return;
		}

		if (!this.rendered) {
			this.firstFrame.then(() => !this.destroyed && this.frame({ animate: false }));
			return;
		}

		const camera = this.viewer.camera;
		const sphere = Cesium.BoundingSphere.fromPoints(points);
		const canvas = this.viewer.scene.canvas;
		const height = canvas.clientHeight || 1;
		const width = canvas.clientWidth || 1;
		const { top = 0, bottom = 0, left = 0, right = 0 } = this.insets();
		const room = { left, top, width: Math.max(80, width - left - right), height: Math.max(80, height - top - bottom) };
		const offset = (range) => new Cesium.HeadingPitchRange(0, Cesium.Math.toRadians(-45), range);
		const before = { destination: camera.position.clone(), orientation: { direction: camera.direction.clone(), up: camera.up.clone() } };
		let range = Math.max(1500, sphere.radius * 2);

		for (let i = 0; i < 5; i++) {
			camera.lookAt(sphere.center, offset(range));
			const box = this.screenBox(points);

			if (box === null) {
				range *= 2;
				continue;
			}

			const fill = Math.max((box.maxX - box.minX) / room.width, (box.maxY - box.minY) / room.height, 0.05);
			range = Math.max(1500, range * Math.min(5, Math.max(0.2, fill * 1.1)));
		}

		camera.lookAt(sphere.center, offset(range));
		const box = this.screenBox(points);
		camera.lookAtTransform(Cesium.Matrix4.IDENTITY);

		// Centre the route in that room: the camera moves the opposite way to the picture.
		if (box) {
			const metresPerPixel = (2 * range * Math.tan(camera.frustum.fovy / 2)) / height;
			camera.moveRight(((box.minX + box.maxX) / 2 - (room.left + room.width / 2)) * metresPerPixel);
			camera.moveDown(((box.minY + box.maxY) / 2 - (room.top + room.height / 2)) * metresPerPixel);
		}

		const after = { destination: camera.position.clone(), orientation: { direction: camera.direction.clone(), up: camera.up.clone() } };

		if (animate && !reducedMotion()) {
			camera.setView(before);
			camera.flyTo({ ...after, duration: 1.5 });
		}

		this.requestRender();
	}

	/* --- Journey ----------------------------------------------------------------------- */

	/**
	 * Flies along the selected route, start to finish, behind and above it, then settles on
	 * the overview. onState('running' | 'paused' | 'ended'), onProgress(share) as it goes.
	 * With reduced motion it goes straight to the overview and answers 'skipped'.
	 */
	startJourney({ onState = null, onProgress = null } = {}) {
		const line = this.lines[this.selected];
		this.stopJourney({ reframe: false });

		if (!line || line.total === 0) {
			return 'unavailable';
		}

		if (reducedMotion()) {
			this.frame({ animate: false });
			onState?.('ended');
			return 'skipped';
		}

		const camera = this.viewer.camera;
		const controller = this.viewer.scene.screenSpaceCameraController;
		const seconds = journeySeconds(line.total);
		const range = journeyRange(line.total);
		const ahead = Math.max(600, line.total * 0.015);
		const journey = { elapsed: 0, last: null, paused: false, heading: null, pitch: -22, onState, onProgress, frame: 0 };
		this.journey = journey;
		controller.enableInputs = false;
		// While flying, no basemap tiles past level 12: the view keeps moving on, and every tile
		// the hidden MapLibre map draws costs main-thread time. Sharper ones fill in on pause or at the end.
		this.setBasemapCap(12);
		this.hideMarker();

		const tick = (now) => {
			if (this.journey !== journey) {
				return;
			}

			// Slow frames still keep time; a long gap (a hidden tab) doesn't jump ahead.
			const dt = journey.last === null ? 0 : Math.min(0.25, (now - journey.last) / 1000);
			journey.last = now;

			if (!journey.paused) {
				journey.elapsed += dt;
				const t = Math.min(1, journey.elapsed / seconds);
				const along = easeInOut(t) * line.total;
				const share = along / line.total;
				const [lng, lat] = line.pointAt(along);
				const target = Cesium.Cartesian3.fromDegrees(lng, lat, this.groundHeight(lng, lat, share));
				journey.heading = turnToward(journey.heading, line.bearingAt(along, ahead), dt);
				camera.lookAt(target, new Cesium.HeadingPitchRange(Cesium.Math.toRadians(journey.heading), Cesium.Math.toRadians(journey.pitch), range));
				this.placeVehicle(lng, lat, this.groundHeight(lng, lat, share), line.bearingAt(along, 60));

				// Keep clear of hillsides behind the route: steeper while too low, back to the usual angle after.
				const position = camera.positionCartographic;
				const ground = this.viewer.scene.globe.getHeight(position);
				const tooLow = ground !== undefined && position.height < ground + 150;
				journey.pitch = tooLow ? Math.max(-60, journey.pitch - 40 * dt) : Math.min(-22, journey.pitch + 10 * dt);

				journey.onProgress?.(share);
				this.requestRender();

				if (t >= 1) {
					this.stopJourney();
					return;
				}
			}

			journey.frame = requestAnimationFrame(tick);
		};

		journey.frame = requestAnimationFrame(tick);
		onState?.('running');
		return 'running';
	}

	setBasemapCap(level) {
		if (this.renderer) {
			this.renderer.levelCap = level;
			this.requestRender();
		}
	}

	pauseJourney(paused = true) {
		if (this.journey) {
			this.journey.paused = paused;
			this.setBasemapCap(paused ? Infinity : 12);
			this.journey.onState?.(paused ? 'paused' : 'running');
		}
	}

	stopJourney({ reframe = true } = {}) {
		const journey = this.journey;

		if (!journey) {
			return;
		}

		this.journey = null;
		cancelAnimationFrame(journey.frame);
		this.hideVehicle();
		this.setBasemapCap(Infinity);
		this.viewer.camera.lookAtTransform(Cesium.Matrix4.IDENTITY);
		this.viewer.scene.screenSpaceCameraController.enableInputs = true;

		if (reframe) {
			this.frame({ animate: true });
		}

		journey.onState?.('ended');
	}

	/* --- Leaving 3D ---------------------------------------------------------------------- */

	destroy() {
		if (this.destroyed) {
			return;
		}

		this.destroyed = true;
		this.stopJourney({ reframe: false });
		this.themeWatch?.disconnect();
		this.themeQuery?.removeEventListener('change', this.themeListener);
		this.handler?.destroy();
		this.renderer?.destroy();

		if (this.viewer) {
			const canvas = this.viewer.scene.canvas;
			const gl = canvas.getContext('webgl2') ?? canvas.getContext('webgl');
			this.viewer.destroy();
			// Give the GPU memory back now rather than whenever the canvas is collected.
			gl?.getExtension('WEBGL_lose_context')?.loseContext();
			this.viewer = null;
		}

		this.container.replaceChildren();
		this.creditWatch?.disconnect();
		this.root?.style.removeProperty('--map-3d-credit-h');
		this.creditContainer?.replaceChildren();
	}
}

/* --- A page's 3D session ------------------------------------------------------------------ */

/**
 * The 3D view as a page uses it: the RouteView in [data-map-3d], the profile scrubber on the
 * page's elevation chart, the "Terrain unavailable" note and the Journey buttons in
 * [data-map-3d-ui]. The page passes a host:
 *   units()                 'imperial' or 'metric'
 *   snapshot()              {lines, selected, profile, ends: {origin, destination}, lookahead}
 *   selectRoute(index)      select as a card tap would; the page then calls select() here
 *   showLookAheadItem(item) as a list tap would; the page then calls focusLookAhead() here
 */
export class ThreeDSession {
	/** The page's vehicle icon ({icon, icon_color} in data-vehicle), or null. */
	static vehicleOf(screen) {
		try {
			const vehicle = JSON.parse(screen.dataset.vehicle || 'null');
			return vehicle?.icon ? vehicle : null;
		} catch (error) {
			return null;
		}
	}

	static async open(options) {
		loadCesiumCss();
		const session = new ThreeDSession(options);

		try {
			await session.view.start();
		} catch (error) {
			session.destroy();
			throw error;
		}

		session.apply(options.host.snapshot());
		return session;
	}

	constructor({ screen, layout, host, config }) {
		const $ = (selector) => screen.querySelector(selector);
		this.screen = screen;
		this.layout = layout;
		this.host = host;
		this.el = {
			container: $('[data-map-3d]'),
			ui: $('[data-map-3d-ui]'),
			credits: $('[data-map-3d-credits]'),
			terrain: $('[data-terrain-note]'),
			journey: $('[data-journey]'),
			pause: $('[data-journey-pause]'),
			pauseLabel: $('[data-journey-pause-label]'),
			exit: $('[data-journey-exit]'),
			chart: $('[data-elevation-chart]'),
		};
		this.el.container.hidden = false;
		this.el.ui.hidden = false;
		this.el.terrain.hidden = true;
		this.renderJourney('ended');

		// The map's own fit padding, less the room it keeps for the locate button (hidden in 3D).
		const padding = () => {
			const { top, bottom, left } = layout.padding();
			return { top, bottom, left, right: left };
		};

		this.view = new RouteView({
			container: this.el.container,
			config,
			root: screen,
			creditContainer: this.el.credits,
			units: host.units(),
			insets: padding,
			onPickRoute: (index, share) => {
				host.selectRoute(index);
				this.highlight(share);
			},
			onPickLookAhead: (item) => host.showLookAheadItem(item),
			onTerrain: ({ available }) => {
				this.el.terrain.hidden = available;
			},
			vehicle: ThreeDSession.vehicleOf(screen),
		});

		this.scrubber = this.el.chart ? new ProfileScrubber(this.el.chart, { units: host.units(), onMove: (share) => this.view.showMarker(share) }) : null;

		this.listeners = [
			[this.el.journey, () => this.startJourney()],
			[this.el.pause, () => this.view.pauseJourney(!this.view.journey?.paused)],
			[this.el.exit, () => this.view.stopJourney()],
		];
		this.listeners.forEach(([button, listener]) => button.addEventListener('click', listener));
	}

	apply({ lines = [], selected = 0, profile = null, ends = {}, lookahead = [] }) {
		this.view.setEnds(ends.origin ?? null, ends.destination ?? null);
		this.view.setLookAhead(lookahead);
		this.setRoutes(lines, selected, profile, { animate: false });
	}

	/** A new plan: the routes, the selected one's profile, and the camera framed on it. */
	setRoutes(lines, selected, profile, { animate = true } = {}) {
		this.view.stopJourney({ reframe: false });
		this.view.setRoutes(lines, selected);
		this.setProfile(profile);
		this.view.frame({ animate });
		this.el.journey.disabled = lines.length === 0;
	}

	/** Another route selected (a card, or a tap on its line): the camera stays where it is, as in 2D. */
	select(index, profile) {
		this.view.stopJourney({ reframe: false });
		this.view.select(index);
		this.setProfile(profile);
	}

	setProfile(profile) {
		this.view.setProfile(profile);
		this.scrubber?.setProfile(profile);
	}

	setEnds(origin, destination) {
		this.view.setEnds(origin, destination);
	}

	setLookAhead(items) {
		this.view.setLookAhead(items);
	}

	focusLookAhead(item) {
		this.view.selectLookAhead(item);
	}

	/** A point share of the way along the selected route, on the profile and the map at once. */
	highlight(share) {
		this.scrubber?.highlight(share);
		this.view.showMarker(share);
	}

	startJourney() {
		this.sheetBefore = this.layout.state;
		this.layout.setSheet('peek');

		const result = this.view.startJourney({
			onState: (state) => this.renderJourney(state),
			onProgress: (share) => this.scrubber?.highlight(share),
		});

		if (result === 'skipped') {
			window.Deck?.toast({ kind: 'info', title: 'Showing the whole trip', text: 'Reduced motion is on, so Journey skips the flyover.' });
		}
	}

	renderJourney(state) {
		const flying = state === 'running' || state === 'paused';
		this.el.journey.hidden = flying;
		this.el.pause.hidden = !flying;
		this.el.exit.hidden = !flying;
		this.el.pauseLabel.textContent = state === 'paused' ? 'Resume' : 'Pause';
		this.el.pause.setAttribute('aria-pressed', state === 'paused' ? 'true' : 'false');

		if (state === 'ended' && this.sheetBefore) {
			this.layout.setSheet(this.sheetBefore);
			this.sheetBefore = null;
		}
	}

	destroy() {
		this.listeners?.forEach(([button, listener]) => button.removeEventListener('click', listener));
		this.view.destroy();
		this.scrubber?.destroy();
		this.el.container.hidden = true;
		this.el.ui.hidden = true;
	}
}

/* --- The elevation profile, scrubbed --------------------------------------------------- */

/**
 * Makes the elevation <svg> a slider while 3D is open: hovering or dragging along it (or the
 * arrow keys) calls onMove(share) and shows a cursor and a reading under it. highlight(share)
 * shows a point picked elsewhere. destroy() puts the chart back exactly as it was, so 2D is
 * untouched.
 */
export class ProfileScrubber {
	constructor(svg, { units = 'imperial', onMove }) {
		this.svg = svg;
		this.units = units;
		this.onMove = onMove;
		this.profile = null;
		this.share = null;

		this.wrap = document.createElement('div');
		this.wrap.className = 'elevation-scrub';
		this.wrap.tabIndex = 0;
		this.wrap.setAttribute('role', 'slider');
		this.wrap.setAttribute('aria-label', 'Point on the route, shown on the 3D map');
		this.wrap.setAttribute('aria-valuemin', '0');
		this.wrap.setAttribute('aria-valuemax', '100');
		this.cursor = Object.assign(document.createElement('span'), { className: 'elevation-cursor' });
		this.cursor.setAttribute('aria-hidden', 'true');
		this.cursor.hidden = true;
		this.dot = Object.assign(document.createElement('span'), { className: 'elevation-dot' });
		this.dot.setAttribute('aria-hidden', 'true');
		this.dot.hidden = true;
		this.readout = Object.assign(document.createElement('p'), { className: 'text-sm nums elevation-readout' });
		this.readout.setAttribute('aria-hidden', 'true');
		this.readout.textContent = 'Drag along the profile to follow it on the map.';

		svg.before(this.wrap);
		this.wrap.append(svg, this.cursor, this.dot);
		this.wrap.after(this.readout);

		const fromEvent = (event) => {
			const box = this.wrap.getBoundingClientRect();
			return box.width > 0 ? (event.clientX - box.left) / box.width : 0;
		};

		this.listeners = {
			pointerdown: (event) => {
				this.wrap.setPointerCapture(event.pointerId);
				this.move(fromEvent(event));
			},
			pointermove: (event) => {
				if (event.pointerType === 'mouse' || this.wrap.hasPointerCapture(event.pointerId)) {
					this.move(fromEvent(event));
				}
			},
			keydown: (event) => {
				const steps = { ArrowRight: 0.01, ArrowUp: 0.01, ArrowLeft: -0.01, ArrowDown: -0.01, PageUp: 0.1, PageDown: -0.1 };
				const current = this.share ?? 0;
				const next = event.key === 'Home' ? 0 : event.key === 'End' ? 1 : steps[event.key] !== undefined ? current + steps[event.key] : null;

				if (next !== null) {
					event.preventDefault();
					this.move(next);
				}
			},
		};

		for (const [type, listener] of Object.entries(this.listeners)) {
			this.wrap.addEventListener(type, listener);
		}
	}

	setProfile(profile) {
		this.profile = Array.isArray(profile) && profile.length > 1 ? profile : null;
		this.share = null;
		this.cursor.hidden = this.dot.hidden = true;
		this.wrap.hidden = this.svg.hasAttribute('hidden');
		this.readout.hidden = this.profile === null;
		this.readout.textContent = 'Drag along the profile to follow it on the map.';
	}

	move(share) {
		this.highlight(share);
		this.onMove?.(this.share);
	}

	/** Shows the point share of the way along, without calling onMove. */
	highlight(share) {
		if (!this.profile) {
			return;
		}

		this.share = Math.min(1, Math.max(0, share));
		const reading = readProfile(this.profile, this.share);
		const heights = this.profile.map(([, metres]) => metres);
		const low = Math.min(...heights);
		const span = Math.max(Math.max(...heights) - low, 100);
		// The chart's own scale (map-core drawElevation): 4 of 80 units inset top and bottom.
		const y = (4 + (1 - (reading.heightM - low) / span) * 72) / 80;

		this.cursor.style.insetInlineStart = this.dot.style.insetInlineStart = `${this.share * 100}%`;
		this.dot.style.insetBlockStart = `${y * 100}%`;
		this.cursor.hidden = this.dot.hidden = false;

		const text = `${formatDistance(reading.distanceM, this.units)} in · ${formatElevation(reading.heightM, this.units)} · ${formatGrade(reading.gradePct)}`;
		this.readout.textContent = text;
		this.wrap.setAttribute('aria-valuenow', String(Math.round(this.share * 100)));
		this.wrap.setAttribute('aria-valuetext', text);
	}

	destroy() {
		for (const [type, listener] of Object.entries(this.listeners)) {
			this.wrap.removeEventListener(type, listener);
		}

		this.wrap.replaceWith(this.svg);
		this.readout.remove();
	}
}
