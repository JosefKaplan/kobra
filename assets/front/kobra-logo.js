import { createTimeline, stagger } from 'animejs';
import poses from './kobra-logo-poses.json';

/**
 * Draws the "g" like the studio's video (kobra-logo-animace.mp4): an S-shaped stroke grows and its middle opens
 * into the ring. The wordmark follows. Plays on the visit's first page and on a reload (Front/_kobraLogo.latte
 * decides, before the first paint) and whenever the mouse enters it.
 *
 * The poses trace the video at 30 fps; each is a flat list of numbers in the logo's units:
 * stroke width | ring: centre x, y and two radius vectors (the second is zero while the ring is closed) |
 * EAR_POINTS points from the ear to the ring | the points from the ring to the tail's end.
 */
const POSE_DURATION = 1000 / 30;
const EAR_START = 7;
const EAR_POINTS = 7;
const TAIL_START = EAR_START + 2 * EAR_POINTS;

export function initKobraLogos() {
	document.querySelectorAll('[data-kobra-logo]').forEach((logo) => {
		if (logo.classList.contains('is-waiting')) {
			try {
				sessionStorage.setItem('kobra-logo-played', '1');
			} catch { /* storage blocked: the intro plays again next time */ }
			playLogo(logo);
		}
		logo.closest('a').addEventListener('pointerenter', (e) => {
			if (e.pointerType === 'mouse' && !logo.classList.contains('is-playing')) playLogo(logo);
		});
	});
}

function playLogo(logo) {
	const stroke = logo.querySelector('.kobra-logo-stroke');
	const glyph = logo.querySelector('.kobra-logo-glyph');
	const letters = logo.querySelectorAll('.kobra-logo-words path');
	const playhead = { pose: 0 };
	const drawingDuration = (poses.length - 1) * POSE_DURATION;
	const draw = () => {
		const pose = poseAt(playhead.pose);
		stroke.setAttribute('d', posePath(pose));
		stroke.setAttribute('stroke-width', pose[0]);
	};

	draw();
	createTimeline({ defaults: { ease: 'linear' }, onComplete: () => logo.classList.remove('is-playing') })
		.add(playhead, { pose: poses.length - 1, duration: drawingDuration, onUpdate: draw }, 0)
		.add(letters, { opacity: [0, 1], translateX: [-14, 0], duration: 420, delay: stagger(28), ease: 'outCubic' }, 800)
		// the exact glyph covers the drawn one before that disappears
		.add(glyph, { opacity: [0, 1], duration: 200 }, drawingDuration);

	logo.classList.replace('is-waiting', 'is-playing') || logo.classList.add('is-playing');
}

function poseAt(position) {
	const index = Math.min(Math.floor(position), poses.length - 2);
	const t = position - index;
	return poses[index].map((value, i) => value + (poses[index + 1][i] - value) * t);
}

function posePath(pose) {
	return smoothPath(pose.slice(EAR_START, TAIL_START)) + ringPath(pose) + smoothPath(pose.slice(TAIL_START));
}

/** A curve through all the points (Catmull–Rom). */
function smoothPath(coordinates) {
	const count = coordinates.length / 2;
	const point = (i) => {
		const clamped = Math.max(0, Math.min(count - 1, i));
		return [coordinates[2 * clamped], coordinates[2 * clamped + 1]];
	};
	let path = `M${point(0)}`;
	for (let i = 0; i < count - 1; i++) {
		const [before, from, to, after] = [point(i - 1), point(i), point(i + 1), point(i + 2)];
		path += `C${from.map((v, axis) => v + (to[axis] - before[axis]) / 6)} ${to.map((v, axis) => v - (after[axis] - from[axis]) / 6)} ${to}`;
	}
	return path;
}

function ringPath([, x, y, ux, uy, vx, vy]) {
	const k = 0.5523; // a quarter of a circle as a Bézier curve
	const at = (u, v) => [x + u * ux + v * vx, y + u * uy + v * vy];
	return `M${at(1, 0)}C${at(1, k)} ${at(k, 1)} ${at(0, 1)}C${at(-k, 1)} ${at(-1, k)} ${at(-1, 0)}`
		+ `C${at(-1, -k)} ${at(-k, -1)} ${at(0, -1)}C${at(k, -1)} ${at(1, -k)} ${at(1, 0)}Z`;
}
