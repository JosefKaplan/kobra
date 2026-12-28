import Modal from 'bootstrap/js/dist/modal';

/**
 * Masonry "book" view (a tile's modal): the on-screen arrows (data-masonry-nav="#modal-id") turn to the
 * sibling tile's book, ← / → keys go through the photos of the open one, a clicked gallery photo swaps
 * places with the main one, and the browser's Back closes the book like the X does.
 */
export function initMasonryBooks() {
	initBookHistory();
	initBookPhotos();
}

/**
 * The open book is a history entry of its own ({book: modalId}), so Back only closes it. The entry decides
 * what is open: everything below changes the history and sync() makes the modals follow. Bootstrap ignores
 * show/hide during an animation, hence another sync() after each one.
 */
function initBookHistory() {
	let openBook = null;
	let isAnimating = false;
	let isGoingBack = false;
	let stage = null;

	const isBook = (el) => el.classList.contains('masonry-book-modal');
	const wantedBook = () => document.getElementById(history.state?.book ?? '');

	const removeStage = () => {
		stage?.remove();
		stage = null;
	};

	const sync = () => {
		if (isAnimating) return;
		const wanted = wantedBook();
		if (openBook === wanted) {
			removeStage();
			return;
		}
		if (!openBook) {
			Modal.getOrCreateInstance(wanted).show();
			return;
		}
		if (wanted && !stage) {
			// the page would flash through between the outgoing book's `hidden` and the
			// incoming one's first frame — keep a page-coloured stage under both meanwhile
			stage = document.createElement('div');
			stage.className = 'book-stage';
			document.body.append(stage);
		}
		Modal.getOrCreateInstance(openBook).hide();
	};

	document.addEventListener('show.bs.modal', ({ target }) => {
		if (!isBook(target)) return;
		if (wantedBook() !== target) history.pushState({ book: target.id }, ''); // opened by its tile
		openBook = target;
		isAnimating = true;
	});

	document.addEventListener('hide.bs.modal', (e) => {
		if (!isBook(e.target)) return;
		if (wantedBook() === e.target) {
			// the X or Esc: leave the history entry, popstate then closes the book
			e.preventDefault();
			if (!isGoingBack) {
				isGoingBack = true; // a double click must not go back twice, off the page
				history.back();
			}
			return;
		}
		isAnimating = true;
	});

	document.addEventListener('shown.bs.modal', ({ target }) => {
		if (!isBook(target)) return;
		delete target.dataset.bookEnter;
		isAnimating = false;
		sync();
	});

	document.addEventListener('hidden.bs.modal', ({ target }) => {
		if (!isBook(target)) return;
		delete target.dataset.bookLeave;
		openBook = null;
		isAnimating = false;
		sync();
	});

	window.addEventListener('popstate', () => {
		isGoingBack = false;
		sync();
	});

	document.addEventListener('click', (e) => {
		const btn = e.target.closest('[data-masonry-nav]');
		if (!btn || isAnimating || isGoingBack) return;
		const target = document.querySelector(btn.dataset.masonryNav);
		if (!target || target === openBook) return;
		// direction only drives the slide animation in _layout.scss
		const direction = btn.classList.contains('book-nav-prev') ? 'prev' : 'next';
		openBook.dataset.bookLeave = direction;
		target.dataset.bookEnter = direction;
		history.replaceState({ book: target.id }, ''); // Back closes the books, it doesn't page through them
		sync();
	});

	sync(); // a page reloaded (or come back to) with a book open
}

/**
 * Photos of a book: the main spot plus the gallery, in the admin order. The main spot always shows the full
 * image, the gallery thumbnails: the main image's size comes from the file itself, so a thumbnail there
 * would make the layout jump.
 */
function initBookPhotos() {
	const books = new WeakMap(); // modal => { spots: <img>[], photos: in the original order, shown: photo in each spot }

	const readBook = (modal) => {
		if (!books.has(modal)) {
			// the DOM goes column by column, --i is the admin order
			const order = (thumb) => Number(thumb.style.getPropertyValue('--i'));
			const thumbs = [...modal.querySelectorAll('.book-thumb')].sort((a, b) => order(a) - order(b));
			const spots = [modal.querySelector('.book-main img'), ...thumbs.map((thumb) => thumb.querySelector('img'))];
			const photos = spots.map((img) => ({ full: img.dataset.full, thumb: img.dataset.thumb, alt: img.alt }));
			books.set(modal, { spots, photos, shown: photos });
		}
		return books.get(modal);
	};

	const arrange = (modal, shown) => {
		const book = readBook(modal);
		const changed = book.spots.filter((img, i) => book.shown[i] !== shown[i]);
		book.spots.forEach((img, i) => {
			if (book.shown[i] === shown[i]) return;
			img.src = i === 0 ? shown[i].full : shown[i].thumb;
			img.alt = shown[i].alt;
		});
		book.shown = shown;
		return changed;
	};

	const change = (modal, shown) => {
		const changed = arrange(modal, shown);
		changed.forEach((img) => img.classList.remove('book-swap'));
		void modal.offsetWidth; // restart the fade-in animation
		changed.forEach((img) => img.classList.add('book-swap'));
		// the main photo may be scrolled away — scroll only the modal itself (scrollIntoView
		// would also scroll the page underneath)
		const { top } = modal.querySelector('.book-main img').getBoundingClientRect();
		if (top < 0) modal.scrollBy({ top: top - 16, behavior: 'smooth' });
	};

	// a clicked gallery photo swaps places with the main one, the rest stays put
	document.addEventListener('click', (e) => {
		const thumb = e.target.closest('.book-thumb');
		if (!thumb) return;
		const modal = thumb.closest('.masonry-book-modal');
		const { spots, shown } = readBook(modal);
		const spot = spots.indexOf(thumb.querySelector('img'));
		const swapped = [...shown];
		[swapped[0], swapped[spot]] = [shown[spot], shown[0]];
		change(modal, swapped);
	});

	// ← / → go through the photos in the original order, round and round; the gallery keeps that order too
	document.addEventListener('keydown', (e) => {
		if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;
		if (e.altKey || e.ctrlKey || e.metaKey || e.shiftKey) return; // Alt/Cmd + ← is the browser's Back
		const modal = document.querySelector('.masonry-book-modal.show');
		if (!modal) return;
		const { photos, shown } = readBook(modal);
		if (photos.length < 2) return;
		const step = e.key === 'ArrowRight' ? 1 : -1;
		const next = photos[(photos.indexOf(shown[0]) + step + photos.length) % photos.length];
		change(modal, [next, ...photos.filter((photo) => photo !== next)]);
	});

	// a book always reopens in its original order (closing it, or paging away with the arrows)
	document.addEventListener('hidden.bs.modal', ({ target }) => {
		if (!books.has(target)) return;
		arrange(target, readBook(target).photos);
		readBook(target).spots.forEach((img) => img.classList.remove('book-swap'));
	});
}
