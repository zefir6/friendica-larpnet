// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Help overlay: labels floating all over the current page, each with a
 * straight arrow to the element it describes. Opened by any
 * [data-larpnet-help] button (nav.tpl), closed by "Close", Esc or a click on
 * the dimmed page.
 *
 * Texts and selectors come from window.LarpnetHelp (php/help.php). Nothing is
 * changed in the page itself. The labels describe what is on the screen; after
 * scrolling or resizing they are laid out again.
 */
(function () {
	"use strict";

	const cfg = window.LarpnetHelp;
	if (!cfg) {
		return;
	}

	const MARGIN = 6; // free space around labels and the screen's edge
	const MIN_ARROW = 22;
	const GRID = 8;
	const MAX_PLACES = 2500; // per label, nearest first
	const TIME_LIMIT = 300; // ms of looking for a better layout
	const START_TOLERANCE = 500;
	const SAMPLE = 20; // the search tries one in so many places at a time
	// What a label's place costs, next to the arrow's length in pixels.
	const COST_ARROW_OVER_LABEL = 1500;
	const COST_ARROWS_CROSS = 500;
	const COST_ARROW_OVER_TARGET = 300;
	const COST_NO_PLACE = 5000;

	let overlay = null;
	let layer = null; // marks, arrows and labels of the current layout
	let bar = null;
	let entries = []; // {target, anchor, title, description, mark, label, arrow, size, places, place}
	let active = null;
	let opener = null;
	let relayoutTimer = 0;

	// --- DOM helpers ------------------------------------------------------

	function el(tag, className, text) {
		const node = document.createElement(tag);
		if (className) {
			node.className = className;
		}
		if (text) {
			node.textContent = text;
		}
		return node;
	}

	function svgEl(tag, attributes) {
		const node = document.createElementNS("http://www.w3.org/2000/svg", tag);
		Object.keys(attributes).forEach(function (name) {
			node.setAttribute(name, attributes[name]);
		});
		return node;
	}

	function isShown(node) {
		const rect = node.getBoundingClientRect();
		// Off-canvas menus sit beside the screen, at full size.
		return rect.width > 2 && rect.height > 2 && rect.right > 0 && rect.left < window.innerWidth
			&& getComputedStyle(node).visibility !== "hidden";
	}

	function isFixed(node) {
		for (let n = node; n && n !== document.body; n = n.parentElement) {
			if (getComputedStyle(n).position === "fixed") {
				return true;
			}
		}
		return false;
	}

	function topbarBottom() {
		return ["topbar-first", "topbar-second"].reduce(function (bottom, id) {
			const node = document.getElementById(id);
			return node && isShown(node) ? Math.max(bottom, node.getBoundingClientRect().bottom) : bottom;
		}, 0);
	}

	// --- Geometry: boxes are {left, top, right, bottom}, lines [x1, y1, x2, y2]

	function boxAt(x, y, size) {
		return { left: x, top: y, right: x + size.width, bottom: y + size.height };
	}

	function boxesOverlap(a, b, margin) {
		return a.left < b.right + margin && a.right > b.left - margin
			&& a.top < b.bottom + margin && a.bottom > b.top - margin;
	}

	function distance(a, b) {
		return Math.hypot(a.left + a.right - b.left - b.right, a.top + a.bottom - b.top - b.bottom) / 2;
	}

	function side(line, x, y) {
		return (line[2] - line[0]) * (y - line[1]) - (line[3] - line[1]) * (x - line[0]);
	}

	function linesCross(a, b) {
		return side(a, b[0], b[1]) * side(a, b[2], b[3]) < 0
			&& side(b, a[0], a[1]) * side(b, a[2], a[3]) < 0;
	}

	// Does the line run through the box? Runs millions of times per layout.
	function lineHitsBox(line, box) {
		const x1 = line[0];
		const y1 = line[1];
		const x2 = line[2];
		const y2 = line[3];
		if ((x1 <= box.left && x2 <= box.left) || (x1 >= box.right && x2 >= box.right)
			|| (y1 <= box.top && y2 <= box.top) || (y1 >= box.bottom && y2 >= box.bottom)) {
			return false;
		}
		// Not beside the box: it misses only with all four corners on one side.
		const a = side(line, box.left, box.top);
		const b = side(line, box.right, box.top);
		const c = side(line, box.left, box.bottom);
		const d = side(line, box.right, box.bottom);
		return !((a > 0 && b > 0 && c > 0 && d > 0) || (a < 0 && b < 0 && c < 0 && d < 0));
	}

	// How far along the line (0..1) it leaves a box that its start is in.
	function exitPoint(x1, y1, x2, y2, box) {
		const dx = x2 - x1;
		const dy = y2 - y1;
		const tx = dx > 0 ? (box.right - x1) / dx : dx < 0 ? (box.left - x1) / dx : Infinity;
		const ty = dy > 0 ? (box.bottom - y1) / dy : dy < 0 ? (box.top - y1) / dy : Infinity;
		return Math.min(tx, ty);
	}

	// Ends of the arrow along one axis: the same where label and element face
	// each other, otherwise the two nearest. Kept off the corners, and on small
	// elements in the middle.
	function arrowEnds(labelFrom, labelTo, anchorFrom, anchorTo) {
		const l = Math.min(12, (labelTo - labelFrom) / 2);
		const a = Math.min(24, (anchorTo - anchorFrom) / 2);
		const from = Math.max(labelFrom + l, anchorFrom + a);
		const to = Math.min(labelTo - l, anchorTo - a);
		if (from <= to) {
			return [(from + to) / 2, (from + to) / 2];
		}
		return labelTo - l < anchorFrom + a ? [labelTo - l, anchorFrom + a] : [labelFrom + l, anchorTo - a];
	}

	/** The straight line from the label's edge to the element's edge. */
	function arrowLine(label, anchor) {
		const x = arrowEnds(label.left, label.right, anchor.left, anchor.right);
		const y = arrowEnds(label.top, label.bottom, anchor.top, anchor.bottom);
		const dx = x[1] - x[0];
		const dy = y[1] - y[0];
		const from = exitPoint(x[0], y[0], x[1], y[1], label);
		const to = 1 - exitPoint(x[1], y[1], x[0], y[0], anchor);
		if (!(to > from)) {
			return null;
		}
		return [x[0] + dx * from, y[0] + dy * from, x[0] + dx * to, y[0] + dy * to];
	}

	// --- What to describe -------------------------------------------------

	/**
	 * The box an element takes on the screen, or null when it is out of view.
	 * Of a big element (a box in the side column, a whole list) only its top left
	 * corner, where the heading is, counts: labels may float over the rest of it.
	 */
	function visibleBox(node, top) {
		const rect = node.getBoundingClientRect();
		const box = {
			left: Math.max(rect.left, 0),
			top: Math.max(rect.top, isFixed(node) ? 0 : top),
			right: Math.min(rect.right, window.innerWidth),
			bottom: Math.min(rect.bottom, window.innerHeight),
		};
		if (box.right - box.left < 8 || box.bottom - box.top < Math.min(14, rect.height)) {
			return null;
		}
		if (rect.width > 200 && !node.closest("#topbar-first")) {
			box.right = Math.min(box.right, box.left + 175);
			box.bottom = Math.min(box.bottom, box.top + 47);
		}
		return box;
	}

	// The post to explain: the first one whose buttons are on the screen.
	function findPost(selector, top) {
		return Array.from(document.querySelectorAll(selector)).find(function (post) {
			const actions = Array.from(post.querySelectorAll(".wall-item-actions")).find(isShown);
			if (!actions) {
				return false;
			}
			const rect = actions.getBoundingClientRect();
			return rect.top > top && rect.bottom < window.innerHeight;
		}) || null;
	}

	function collect() {
		const top = topbarBottom();
		const found = [];
		cfg.groups.forEach(function (group) {
			const root = group.within ? findPost(group.within, top) : document;
			if (!root) {
				return;
			}
			group.items.forEach(function (item) {
				const target = Array.from(root.querySelectorAll(item[0])).find(isShown);
				const anchor = target && visibleBox(target, top);
				if (anchor) {
					found.push({ target: target, anchor: anchor, title: item[1], description: item[2], full: !!group.full, place: null });
				}
			});
		});
		return found;
	}

	// --- Layout -----------------------------------------------------------

	/** Every place for one label that is clear of the elements, cheapest first. */
	function listPlaces(entry, obstacles) {
		const maxX = window.innerWidth - entry.size.width - MARGIN;
		const maxY = window.innerHeight - entry.size.height - MARGIN;
		const places = [];
		for (let y = MARGIN; y <= maxY; y += GRID) {
			for (let x = MARGIN; x <= maxX; x += GRID) {
				const box = boxAt(x, y, entry.size);
				if (obstacles.some((obstacle) => boxesOverlap(box, obstacle, MARGIN))) {
					continue;
				}
				const line = arrowLine(box, entry.anchor);
				const length = line ? Math.hypot(line[2] - line[0], line[3] - line[1]) : 0;
				if (length >= MIN_ARROW) {
					places.push({ box: box, line: line, cost: length });
				}
			}
		}
		places.forEach(function (place) {
			obstacles.forEach(function (obstacle) {
				if (obstacle !== entry.anchor && lineHitsBox(place.line, obstacle)) {
					place.cost += COST_ARROW_OVER_TARGET;
				}
			});
		});
		return places.sort((a, b) => a.cost - b.cost).slice(0, MAX_PLACES);
	}

	// What two labels cost each other; Infinity when they overlap.
	function conflict(a, b) {
		if (boxesOverlap(a.box, b.box, MARGIN)) {
			return Infinity;
		}
		return (lineHitsBox(a.line, b.box) || lineHitsBox(b.line, a.box) ? COST_ARROW_OVER_LABEL : 0)
			+ (linesCross(a.line, b.line) ? COST_ARROWS_CROSS : 0);
	}

	/**
	 * Puts the label in its cheapest place, with the others where they are.
	 * Looks at every step-th place only, from the given one on.
	 */
	function settle(entry, first, step) {
		const placed = entries.filter((other) => other !== entry && other.place).map((other) => other.place);
		let bestCost = Infinity;
		entry.place = null;
		for (let at = first; at < entry.places.length; at += step) {
			const place = entry.places[at];
			if (place.cost >= bestCost) {
				break;
			}
			let cost = place.cost;
			for (let i = 0; i < placed.length && cost < bestCost; i++) {
				cost += conflict(place, placed[i]);
			}
			if (cost < bestCost) {
				bestCost = cost;
				entry.place = place;
			}
		}
	}

	function settleFully(entry) {
		settle(entry, 0, 1);
	}

	// What the given labels cost, with each other and with all the rest.
	function costOf(group) {
		let cost = 0;
		group.forEach(function (entry, i) {
			if (!entry.place) {
				cost += COST_NO_PLACE;
				return;
			}
			cost += entry.place.cost;
			entries.forEach(function (other) {
				const at = group.indexOf(other);
				if (other.place && other !== entry && (at === -1 || at > i)) {
					cost += conflict(entry.place, other.place);
				}
			});
		});
		return cost;
	}

	/**
	 * Simulated annealing: moves a label to one of its better places, lets the
	 * labels it disturbs settle again, and keeps the result if the whole got
	 * better -- or, early on, not much worse, so as not to get stuck.
	 */
	function improve(timeLimit) {
		const start = performance.now();
		let seed = 1; // not Math.random(): the same page should look much the same each time
		function random() {
			seed = (seed * 16807) % 2147483647;
			return seed / 2147483647;
		}
		for (;;) {
			const progress = (performance.now() - start) / timeLimit;
			if (progress >= 1) {
				break;
			}
			const tolerance = START_TOLERANCE * Math.pow(1 - progress, 2);
			const entry = entries[Math.floor(random() * entries.length)];
			const place = entry.places[Math.floor(Math.pow(random(), 3) * entry.places.length)];
			if (!place) {
				continue;
			}
			const group = [entry].concat(entries.filter(function (other) {
				return other !== entry && (!other.place || conflict(place, other.place) > 0);
			}));
			if (group.length > 7) {
				continue;
			}
			const placesBefore = group.map((member) => member.place);
			const costBefore = costOf(group);
			group.forEach(function (member) {
				member.place = null;
			});
			entry.place = place;
			group.slice(1).sort(() => random() - 0.5).forEach(function (member) {
				settle(member, Math.floor(random() * SAMPLE), SAMPLE);
			});
			if (costOf(group) > costBefore + tolerance * random()) {
				group.forEach(function (member, i) {
					member.place = placesBefore[i];
				});
			}
		}
		for (let round = 0; round < 3; round++) {
			entries.forEach(settleFully);
		}
	}

	// Labels to shrink next.
	function findMisfits(lastAttempt) {
		const misfits = new Set();
		const canShrink = (entry) => !entry.full && !entry.compact;
		entries.forEach(function (entry, i) {
			if (!entry.place) {
				if (canShrink(entry) || (lastAttempt && !entry.compact)) {
					misfits.add(entry);
				} else if (!entry.compact) {
					// Make room: shrink what is around it.
					entries.filter(canShrink)
						.sort((a, b) => distance(a.anchor, entry.anchor) - distance(b.anchor, entry.anchor))
						.slice(0, 4).forEach((other) => misfits.add(other));
					misfits.add(entry);
				}
				return;
			}
			entries.slice(0, i).forEach(function (other) {
				if (other.place && conflict(entry.place, other.place) >= COST_ARROW_OVER_LABEL) {
					const shrinks = [entry, other].find(canShrink);
					if (shrinks) {
						misfits.add(shrinks);
					}
				}
			});
		});
		return Array.from(misfits);
	}

	/**
	 * Finds a place for every label. One that fits nowhere without an arrow
	 * running over a label shrinks to its title; pointing at it shows the rest.
	 * The main ones (entry.full) keep their text: others shrink instead, and an
	 * arrow may pass under a label. Only without any place do they shrink too.
	 */
	function arrange() {
		if (!entries.length) {
			return;
		}
		const obstacles = entries.map((entry) => entry.anchor);
		// A plain box: reading a DOMRect's sides this often takes a second.
		const barRect = bar.getBoundingClientRect();
		obstacles.push({ left: barRect.left, top: barRect.top, right: barRect.right, bottom: barRect.bottom });
		function prepare(entry) {
			entry.size = { width: entry.label.offsetWidth, height: entry.label.offsetHeight };
			entry.places = listPlaces(entry, obstacles);
			entry.place = null;
		}
		entries.forEach(prepare);
		entries.forEach(settleFully);
		improve(TIME_LIMIT);

		for (let attempt = 0; attempt < 3; attempt++) {
			const misfits = findMisfits(attempt === 2);
			if (!misfits.length) {
				break;
			}
			misfits.forEach(function (entry) {
				if (!entry.full || attempt === 2) {
					entry.compact = true;
					entry.label.classList.add("is-compact");
				}
				prepare(entry);
			});
			misfits.forEach(settleFully);
			improve(TIME_LIMIT / 3);
		}
	}

	// --- Drawing ----------------------------------------------------------

	function activate(entry) {
		if (active === entry) {
			return;
		}
		active = entry;
		entries.forEach(function (other) {
			[other.mark, other.label, other.arrow].forEach(function (node) {
				node.classList.toggle("is-active", other === entry);
			});
		});
		if (entry && entry.compact && entry.place) {
			// Opened up, it may reach over the screen's edge: keep it inside.
			const box = entry.place.box;
			entry.label.style.left = Math.max(MARGIN, Math.min(box.left, window.innerWidth - entry.label.offsetWidth - MARGIN)) + "px";
			entry.label.style.top = Math.max(MARGIN, Math.min(box.top, window.innerHeight - entry.label.offsetHeight - MARGIN)) + "px";
		}
	}

	function draw() {
		active = null;
		layer.replaceChildren();
		entries = collect();

		const svg = svgEl("svg", { class: "larpnet-help-arrows", "aria-hidden": "true" });
		const marker = svgEl("marker", {
			id: "larpnet-help-arrowhead", viewBox: "0 0 10 10", refX: 9, refY: 5,
			markerWidth: 11, markerHeight: 11, markerUnits: "userSpaceOnUse", orient: "auto",
		});
		marker.appendChild(svgEl("path", { d: "M0 0 L10 5 L0 10 z" }));
		svg.appendChild(marker);

		entries.forEach(function (entry) {
			entry.mark = el("div", "larpnet-help-mark");
			entry.mark.style.left = entry.anchor.left + "px";
			entry.mark.style.top = entry.anchor.top + "px";
			entry.mark.style.width = entry.anchor.right - entry.anchor.left + "px";
			entry.mark.style.height = entry.anchor.bottom - entry.anchor.top + "px";

			entry.label = el("div", "larpnet-help-label");
			entry.label.tabIndex = 0;
			entry.label.appendChild(el("strong", "", entry.title));
			entry.label.appendChild(el("span", "", entry.description));

			entry.arrow = svgEl("g", {});
			svg.appendChild(entry.arrow);
			layer.appendChild(entry.mark);
		});
		layer.appendChild(svg);
		entries.forEach(function (entry) {
			layer.appendChild(entry.label);
		});
		arrange();

		entries.forEach(function (entry) {
			if (!entry.place) {
				entry.label.hidden = true;
				return;
			}
			const line = entry.place.line;
			const points = { x1: line[0], y1: line[1], x2: line[2], y2: line[3] };
			// A dark line under the bright one keeps it readable on any page.
			entry.arrow.appendChild(svgEl("line", Object.assign({ class: "larpnet-help-arrow-edge" }, points)));
			entry.arrow.appendChild(svgEl("line", Object.assign({
				class: "larpnet-help-arrow-line", "marker-end": "url(#larpnet-help-arrowhead)",
			}, points)));
			entry.label.style.left = entry.place.box.left + "px";
			entry.label.style.top = entry.place.box.top + "px";

			[entry.mark, entry.label].forEach(function (node) {
				node.addEventListener("mouseenter", () => activate(entry));
				node.addEventListener("mouseleave", () => activate(null));
				node.addEventListener("click", () => activate(entry));
			});
			entry.label.addEventListener("focus", () => activate(entry));
		});
		layer.classList.remove("is-moving");
	}

	// While the page moves the labels would point at nothing: hide them and lay
	// them out again once it rests.
	function relayout() {
		if (!overlay) {
			return;
		}
		layer.classList.add("is-moving");
		clearTimeout(relayoutTimer);
		relayoutTimer = setTimeout(draw, 180);
	}

	// --- Opening and closing ----------------------------------------------

	function onKeydown(e) {
		if (e.key === "Escape") {
			e.preventDefault();
			e.stopPropagation();
			close();
			return;
		}
		if (e.key !== "Tab") {
			return;
		}
		// Keep the focus in the overlay while it is open.
		const stops = Array.from(overlay.querySelectorAll("button, .larpnet-help-label:not([hidden])"));
		const at = stops.indexOf(document.activeElement);
		e.preventDefault();
		stops[(at + (e.shiftKey ? -1 : 1) + stops.length) % stops.length].focus({ preventScroll: true });
	}

	function open(button) {
		opener = button;
		overlay = el("div");
		overlay.id = "larpnet-help";
		overlay.setAttribute("role", "dialog");
		overlay.setAttribute("aria-modal", "true");
		overlay.setAttribute("aria-label", cfg.title);

		layer = el("div", "larpnet-help-layer");
		bar = el("div", "larpnet-help-bar");
		if (document.documentElement.scrollHeight > window.innerHeight + 40) {
			bar.appendChild(el("span", "", cfg.hint));
		}
		const closeButton = el("button", "", cfg.close);
		closeButton.type = "button";
		closeButton.addEventListener("click", close);
		bar.appendChild(closeButton);

		overlay.appendChild(layer);
		overlay.appendChild(bar);
		overlay.addEventListener("click", function (e) {
			if (e.target === overlay || e.target === layer) {
				close();
			}
		});
		document.body.appendChild(overlay);
		// The layout takes a moment: let the dimmed page show first.
		relayoutTimer = setTimeout(draw, 30);
		closeButton.focus({ preventScroll: true });

		document.addEventListener("keydown", onKeydown, true);
		window.addEventListener("scroll", relayout, { passive: true, capture: true });
		window.addEventListener("resize", relayout);
	}

	function close() {
		if (!overlay) {
			return;
		}
		clearTimeout(relayoutTimer);
		document.removeEventListener("keydown", onKeydown, true);
		window.removeEventListener("scroll", relayout, { capture: true });
		window.removeEventListener("resize", relayout);
		overlay.remove();
		overlay = null;
		layer = null;
		bar = null;
		entries = [];
		active = null;
		if (opener && isShown(opener)) {
			opener.focus({ preventScroll: true });
		}
		opener = null;
	}

	document.addEventListener("click", function (e) {
		const button = e.target.closest("[data-larpnet-help]");
		if (!button) {
			return;
		}
		e.preventDefault();
		if (overlay) {
			close();
			return;
		}
		// On phones the button is inside the right-hand menu, which covers the
		// page; on desktops a label in the top bar may still be sliding shut.
		const wasInMenu = document.body.classList.contains("offcanvas-right-active");
		document.body.classList.remove("offcanvas-right-active");
		setTimeout(function () {
			if (!overlay) {
				open(button);
			}
		}, wasInMenu ? 350 : 220);
	});
})();
