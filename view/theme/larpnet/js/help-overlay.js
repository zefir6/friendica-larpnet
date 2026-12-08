// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Help overlay: numbers every known part of the current page and describes
 * each one in a list, with an arrow from the highlighted description to its
 * element. Opened by any [data-larpnet-help] button (nav.tpl),
 * closed by the same button, the X, Esc or a click on the dimmed page.
 *
 * Texts and selectors come from window.LarpnetHelp (php/help.php). Nothing is
 * changed in the page itself: the marks are boxes drawn in the overlay over
 * the elements' positions, and follow them on scroll and resize.
 */
(function () {
	"use strict";

	const cfg = window.LarpnetHelp;
	if (!cfg) {
		return;
	}

	let overlay = null;
	let panel = null;
	let arrow = null;
	let entries = []; // {target, mark, item, fixed}
	let active = null;
	let opener = null;
	let frame = 0;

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

	function clamp(value, min, max) {
		return Math.max(min, Math.min(max, value));
	}

	function isShown(node) {
		const rect = node.getBoundingClientRect();
		// Off-canvas menus sit beside the screen, at full size.
		return rect.width > 2 && rect.height > 2 && rect.right > 0 && rect.left < window.innerWidth
			&& getComputedStyle(node).visibility !== "hidden";
	}

	function firstShown(root, selector) {
		return Array.from(root.querySelectorAll(selector)).find(isShown) || null;
	}

	function topbarBottom() {
		return ["topbar-first", "topbar-second"].reduce(function (bottom, id) {
			const bar = document.getElementById(id);
			return bar && isShown(bar) ? Math.max(bottom, bar.getBoundingClientRect().bottom) : bottom;
		}, 0);
	}

	// The post to explain: the first one whose buttons are still below the top bars.
	function findPost(selector) {
		const top = topbarBottom();
		return Array.from(document.querySelectorAll(selector)).find(function (post) {
			const actions = firstShown(post, ".wall-item-actions");
			return actions && actions.getBoundingClientRect().top > top;
		}) || null;
	}

	function isFixed(node) {
		for (let n = node; n && n !== document.body; n = n.parentElement) {
			if (getComputedStyle(n).position === "fixed") {
				return true;
			}
		}
		return false;
	}

	// Number the elements the way they are read: row by row, left to right.
	function byPosition(a, b) {
		const rectA = a.target.getBoundingClientRect();
		const rectB = b.target.getBoundingClientRect();
		const row = function (rect) {
			return Math.floor((rect.top + rect.bottom) / 2 / 50);
		};
		return row(rectA) - row(rectB) || rectA.left - rectB.left || rectA.top - rectB.top;
	}

	function pageIsDark() {
		const rgb = (getComputedStyle(document.body).color.match(/[\d.]+/g) || []).map(Number);
		return rgb.length >= 3 && (rgb[0] + rgb[1] + rgb[2]) / 3 > 140;
	}

	function buildArrow() {
		const svg = svgEl("svg", { id: "larpnet-help-arrow", "aria-hidden": "true" });
		const marker = svgEl("marker", {
			id: "larpnet-help-arrowhead", viewBox: "0 0 10 10", refX: 8, refY: 5,
			markerWidth: 14, markerHeight: 14, markerUnits: "userSpaceOnUse", orient: "auto",
		});
		marker.appendChild(svgEl("path", { d: "M0 0 L10 5 L0 10 z" }));
		svg.appendChild(marker);
		// A dark line under the bright one keeps it readable on any page.
		svg.appendChild(svgEl("path", { class: "larpnet-help-arrow-edge" }));
		svg.appendChild(svgEl("path", { class: "larpnet-help-arrow-line", "marker-end": "url(#larpnet-help-arrowhead)" }));
		return svg;
	}

	/**
	 * Where the arrow runs: start on the panel's edge, end beside the mark, and
	 * the direction (unit vector) in which it leaves and arrives. Null when the
	 * element is off screen or under the panel.
	 */
	function arrowRoute(entry) {
		if (entry.mark.hidden) {
			return null;
		}
		const gap = 5;
		const box = entry.mark.getBoundingClientRect();
		const badge = entry.mark.firstChild.getBoundingClientRect();
		const from = panel.getBoundingClientRect();
		const centerX = (box.left + box.right) / 2;
		const centerY = (box.top + box.bottom) / 2;
		const below = Math.max(box.bottom, badge.bottom) + gap;
		if (box.bottom <= 0 || box.top >= window.innerHeight) {
			return null;
		}

		// Straight above or below the panel (always so for the phones' sheet).
		if (box.right > from.left && box.left < from.right) {
			const x = clamp(centerX, from.left + 16, from.right - 16);
			if (below < from.top) {
				return { start: [x, from.top], out: [0, -1], end: [centerX, below], into: [0, -1] };
			}
			if (box.top - gap > from.bottom) {
				return { start: [x, from.bottom], out: [0, 1], end: [centerX, box.top - gap], into: [0, 1] };
			}
			return null;
		}

		// Beside it: leave next to the description, or the list's edge when it is scrolled away.
		const list = panel.querySelector(".larpnet-help-list").getBoundingClientRect();
		const item = entry.item.getBoundingClientRect();
		const y = clamp((item.top + item.bottom) / 2, list.top + 10, list.bottom - 10);
		const toLeft = box.right <= from.left;
		const route = { start: [toLeft ? from.left : from.right, y], out: [toLeft ? -1 : 1, 0] };
		const isWide = box.width > 150 && !entry.fixed;
		if (!isWide && y > below + 30) {
			route.end = [centerX, below];
			route.into = [0, -1];
		} else if (!isWide && y < box.top - 30) {
			route.end = [centerX, box.top - gap];
			route.into = [0, 1];
		} else {
			route.end = [toLeft ? box.right + gap : box.left - gap, centerY];
			route.into = route.out;
		}
		return route;
	}

	function drawArrow() {
		const route = active && arrowRoute(active);
		arrow.classList.toggle("is-shown", !!route);
		if (!route) {
			return;
		}
		const start = route.start;
		const end = route.end;
		const bend = Math.min(160, Math.hypot(end[0] - start[0], end[1] - start[1]) / 2);
		const d = "M" + start.join(" ")
			+ " C" + (start[0] + route.out[0] * bend) + " " + (start[1] + route.out[1] * bend)
			+ " " + (end[0] - route.into[0] * bend) + " " + (end[1] - route.into[1] * bend)
			+ " " + end.join(" ");
		arrow.querySelectorAll(":scope > path").forEach(function (path) {
			path.setAttribute("d", d);
		});
	}

	function place() {
		frame = 0;
		if (!overlay) {
			return;
		}
		const top = topbarBottom();
		entries.forEach(function (entry) {
			const rect = entry.target.getBoundingClientRect();
			const covered = !entry.fixed && rect.top < top;
			const clippedTop = covered ? top : rect.top;
			const height = rect.bottom - clippedTop;
			entry.mark.hidden = rect.width <= 2 || height < 8;
			entry.mark.style.left = rect.left + "px";
			entry.mark.style.top = clippedTop + "px";
			entry.mark.style.width = rect.width + "px";
			entry.mark.style.height = height + "px";
			entry.mark.classList.toggle("is-large", rect.height > 70);
			entry.mark.classList.toggle("is-small", rect.height < 34);
		});
		drawArrow();
	}

	function schedulePlace() {
		if (!frame) {
			frame = requestAnimationFrame(place);
		}
	}

	function activate(entry) {
		if (active === entry) {
			return;
		}
		[[active, false], [entry, true]].forEach(function (pair) {
			if (pair[0]) {
				pair[0].mark.classList.toggle("is-active", pair[1]);
				pair[0].item.classList.toggle("is-active", pair[1]);
			}
		});
		active = entry;
		schedulePlace();
	}

	// Bring the element into the part of the page the panel leaves free.
	function reveal(entry) {
		if (entry.fixed) {
			return;
		}
		const rect = entry.target.getBoundingClientRect();
		const top = topbarBottom() + 16;
		const panelRect = panel.getBoundingClientRect();
		const isSheet = panelRect.width >= window.innerWidth;
		const bottom = (isSheet ? panelRect.top : window.innerHeight) - 24;
		if (rect.top < top || rect.bottom > bottom) {
			const offset = rect.height > bottom - top ? top : top + (bottom - top - rect.height) / 2;
			window.scrollBy({ top: rect.top - offset, behavior: "smooth" });
		}
	}

	// On narrower desktops the panel covers the end of the post column: when the
	// clicked entry's element is under it, the panel moves to the other side.
	function uncover(entry) {
		const rect = entry.target.getBoundingClientRect();
		const panelRect = panel.getBoundingClientRect();
		const isSheet = panelRect.width >= window.innerWidth;
		if (!isSheet && rect.right > panelRect.left && rect.left < panelRect.right
			&& rect.width < panelRect.width) {
			panel.classList.toggle("is-left");
			schedulePlace();
		}
	}

	function addEntry(target, title, description, list) {
		const number = String(entries.length + 1);

		const mark = el("button", "larpnet-help-mark");
		mark.type = "button";
		mark.tabIndex = -1; // the list is the keyboard's way through
		mark.setAttribute("aria-hidden", "true");
		mark.appendChild(el("span", "larpnet-help-number", number));

		const item = el("button", "larpnet-help-item");
		item.type = "button";
		const text = el("span");
		text.appendChild(el("strong", "", title));
		text.appendChild(el("span", "", description));
		item.appendChild(el("span", "larpnet-help-number", number));
		item.appendChild(text);

		const entry = { target: target, mark: mark, item: item, fixed: isFixed(target) };

		function showItem() {
			activate(entry);
			item.scrollIntoView({ block: "nearest" });
		}
		mark.addEventListener("mouseenter", showItem);
		mark.addEventListener("click", showItem);
		item.addEventListener("mouseenter", function () {
			activate(entry);
		});
		item.addEventListener("focus", function () {
			activate(entry);
		});
		item.addEventListener("click", function () {
			activate(entry);
			reveal(entry);
			if (!entry.fixed) {
				uncover(entry);
			}
		});

		entries.push(entry);
		overlay.appendChild(mark);
		list.appendChild(item);
	}

	function buildPanel() {
		panel = el("div");
		panel.id = "larpnet-help-panel";
		panel.tabIndex = -1;
		panel.setAttribute("role", "dialog");
		panel.setAttribute("aria-modal", "true");
		panel.setAttribute("aria-labelledby", "larpnet-help-title");

		const header = el("div", "larpnet-help-header");
		const heading = el("div", "larpnet-help-heading");
		const title = el("h2", "", cfg.title);
		title.id = "larpnet-help-title";
		heading.appendChild(title);
		heading.appendChild(el("p", "", cfg.intro));
		const closeBtn = el("button", "larpnet-help-close");
		closeBtn.type = "button";
		closeBtn.setAttribute("aria-label", cfg.close);
		closeBtn.appendChild(el("i", "ri ri-close-line"));
		closeBtn.addEventListener("click", close);
		header.appendChild(heading);
		header.appendChild(closeBtn);
		panel.appendChild(header);

		const list = el("div", "larpnet-help-list");
		cfg.groups.forEach(function (group) {
			const root = group.within ? findPost(group.within) : document;
			if (!root) {
				return;
			}
			const found = group.items.map(function (item) {
				return { target: firstShown(root, item[0]), title: item[1], description: item[2] };
			}).filter(function (item) {
				return item.target;
			}).sort(byPosition);
			if (found.length) {
				list.appendChild(el("h3", "", group.title));
				found.forEach(function (item) {
					addEntry(item.target, item.title, item.description, list);
				});
			}
		});
		panel.appendChild(list);
		overlay.appendChild(panel);
	}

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
		// Keep the focus in the panel while it is open.
		const buttons = panel.querySelectorAll("button");
		const first = buttons[0];
		const last = buttons[buttons.length - 1];
		if (!panel.contains(document.activeElement)) {
			e.preventDefault();
			first.focus();
		} else if (e.shiftKey && (document.activeElement === first || document.activeElement === panel)) {
			e.preventDefault();
			last.focus();
		} else if (!e.shiftKey && document.activeElement === last) {
			e.preventDefault();
			first.focus();
		}
	}

	function open(button) {
		opener = button;
		overlay = el("div");
		overlay.id = "larpnet-help";
		overlay.classList.toggle("is-dark", pageIsDark());
		overlay.addEventListener("click", function (e) {
			if (e.target === overlay) {
				close();
			}
		});
		buildPanel();
		arrow = buildArrow();
		overlay.appendChild(arrow);
		activate(entries[0] || null);
		document.body.appendChild(overlay);
		place();
		// A label in the top bar may still be sliding in or out.
		setTimeout(schedulePlace, 300);
		panel.focus({ preventScroll: true });

		document.addEventListener("keydown", onKeydown, true);
		window.addEventListener("scroll", schedulePlace, { passive: true, capture: true });
		window.addEventListener("resize", schedulePlace);
	}

	function close() {
		if (!overlay) {
			return;
		}
		document.removeEventListener("keydown", onKeydown, true);
		window.removeEventListener("scroll", schedulePlace, { capture: true });
		window.removeEventListener("resize", schedulePlace);
		overlay.remove();
		overlay = null;
		panel = null;
		arrow = null;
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
		// On phones the button is inside the right-hand menu, which covers the page.
		const wasInMenu = document.body.classList.contains("offcanvas-right-active");
		document.body.classList.remove("offcanvas-right-active");
		setTimeout(function () {
			if (!overlay) {
				open(button);
			}
		}, wasInMenu ? 350 : 0);
	});
})();
