import Modal from 'bootstrap/js/dist/modal';

/** Closes the phone menu once a link is followed: the link may be an anchor on the same page, and Back must not return to an open menu. */
export function initSiteMenu() {
	const menu = document.getElementById('site-menu');
	if (!menu) return;

	let isOpening = false;
	menu.addEventListener('show.bs.modal', () => { isOpening = true; });
	menu.addEventListener('shown.bs.modal', () => { isOpening = false; });

	menu.addEventListener('click', (e) => {
		const link = e.target.closest('a');
		if (!link) return;

		// Once hidden, Bootstrap focuses the hamburger, which scrolls back to the header, so an anchor has to wait for that.
		if (isAnchorOnThisPage(link) && !link.target && !e.metaKey && !e.ctrlKey && !e.shiftKey) {
			e.preventDefault();
			menu.addEventListener('hidden.bs.modal', () => location.assign(link.href), { once: true });
		}

		// Bootstrap ignores hide() during the opening animation.
		const closeMenu = () => Modal.getInstance(menu)?.hide();
		if (isOpening) {
			menu.addEventListener('shown.bs.modal', closeMenu, { once: true });
		} else {
			closeMenu();
		}
	});
}

function isAnchorOnThisPage(link) {
	return link.hash !== '' && link.origin === location.origin && link.pathname === location.pathname && link.search === location.search;
}
