/* A pretend GPS for testing navigation at a desk (development only: the driving view never
 * offers it when APP_ENV is production).
 *
 * It drives the route at a steady speed and hands out fixes exactly as the browser's
 * Geolocation would, with a few metres of noise, one per simulated second. Everything
 * downstream (engine, voice, view) is the same as on a real drive. A multiplier runs the
 * clock faster; the engine reads time from now(), so "10 s" still means ten simulated seconds.
 *
 * Faults to inject: a wrong turn (off at right angles for 200 m, then onward until rerouted),
 * a GPS outage, and a spell of poor accuracy.
 */
import { bearingBetween, destinationPoint, distanceBetween } from './nav-engine.js';

const MPS_PER_MPH = 0.44704;

export class NavSim {
	/**
	 * @param {object} options
	 * @param {Array<[number, number]>} options.coordinates the route, [lng, lat]
	 * @param {number} [options.mph]
	 * @param {number} [options.multiplier] 1 is real time, 4 is four times as fast
	 * @param {(fix: object) => void} options.onFix
	 * @param {() => number} [options.random] for repeatable tests
	 */
	constructor({ coordinates, mph = 45, multiplier = 1, onFix, random = Math.random }) {
		this.onFix = onFix;
		this.random = random;
		this.mph = mph;
		this.multiplier = multiplier;
		this.clock = Date.now();
		this.timer = null;
		this.detour = null;
		this.lostUntil = 0;
		this.poorUntil = 0;
		this.setPath(coordinates);
	}

	/** Simulated time, in ms: what the engine's GPS-lost timer runs on. */
	now() {
		return this.clock;
	}

	get running() {
		return this.timer !== null;
	}

	get speedMps() {
		return this.finished ? 0 : this.mph * MPS_PER_MPH;
	}

	setPath(coordinates) {
		this.path = coordinates;
		this.along = [0];

		for (let i = 1; i < coordinates.length; i++) {
			this.along.push(this.along[i - 1] + distanceBetween(coordinates[i - 1], coordinates[i]));
		}

		this.distance = 0;
		this.finished = false;
	}

	/** A reroute: drive from where the car is to the new route's start, then along it. */
	setRoute(coordinates) {
		const here = this.position().point;
		this.detour = null;
		this.setPath(distanceBetween(here, coordinates[0]) > 1 ? [here, ...coordinates] : coordinates);
	}

	start() {
		if (this.timer === null) {
			this.timer = setInterval(() => this.tick(), 1000 / this.multiplier);
			this.tick();
		}
	}

	stop() {
		clearInterval(this.timer);
		this.timer = null;
	}

	setSpeed(mph) {
		this.mph = mph;
	}

	setMultiplier(multiplier) {
		this.multiplier = multiplier;

		if (this.running) {
			this.stop();
			this.start();
		}
	}

	/** Off the route at right angles for 200 m, then straight on (up to 1.5 km) until rerouted. */
	wrongTurn() {
		const { point, bearing } = this.position();
		this.detour = { origin: point, bearing: (bearing + 90) % 360, travelled: 0 };
	}

	/** No fixes for $seconds of simulated time, while the car keeps moving. */
	gpsLoss(seconds = 15) {
		this.lostUntil = this.clock + seconds * 1000;
	}

	/** Fixes with 80 m accuracy and as much scatter, for $seconds. */
	poorAccuracy(seconds = 20) {
		this.poorUntil = this.clock + seconds * 1000;
	}

	/** Where the car is now, and which way it points. */
	position() {
		if (this.detour) {
			return { point: destinationPoint(this.detour.origin, this.detour.bearing, this.detour.travelled), bearing: this.detour.bearing };
		}

		const { path, along } = this;
		const at = Math.min(this.distance, along[along.length - 1]);
		let i = 0;

		while (i < path.length - 2 && along[i + 1] < at) {
			i++;
		}

		const segment = along[i + 1] - along[i];
		const t = segment > 0 ? (at - along[i]) / segment : 0;

		return {
			point: [path[i][0] + (path[i + 1][0] - path[i][0]) * t, path[i][1] + (path[i + 1][1] - path[i][1]) * t],
			bearing: bearingBetween(path[i], path[i + 1]),
		};
	}

	/** One simulated second. */
	tick() {
		this.clock += 1000;
		const step = this.speedMps;

		if (this.detour) {
			this.detour.travelled = Math.min(1500, this.detour.travelled + step);
		} else {
			this.distance += step;
			this.finished = this.distance >= this.along[this.along.length - 1];
		}

		if (this.clock < this.lostUntil) {
			return;
		}

		const { point, bearing } = this.position();
		const poor = this.clock < this.poorUntil;
		const moving = !this.finished && !(this.detour && this.detour.travelled >= 1500);
		const scatter = poor ? 40 : 3;
		const offset = destinationPoint(point, this.random() * 360, Math.abs(this.gaussian()) * scatter);

		this.onFix({
			lat: offset[1],
			lng: offset[0],
			accuracy: poor ? 80 : 5 + this.random() * 4,
			heading: moving ? (bearing + this.gaussian() * 3 + 360) % 360 : null,
			speed: moving ? step * (1 + this.gaussian() * 0.02) : 0,
			timestamp: this.clock,
		});
	}

	gaussian() {
		const u = Math.max(Number.EPSILON, this.random());
		return Math.sqrt(-2 * Math.log(u)) * Math.cos(2 * Math.PI * this.random());
	}
}
