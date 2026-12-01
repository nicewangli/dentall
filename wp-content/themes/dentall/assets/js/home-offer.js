/* 原生 details 保留无脚本手动开合；自动打开不会抢走当前焦点。 */
(() => {
	'use strict';
	const offer = document.querySelector('.dentall-home-offer');
	if (!offer) return;
	const trigger = offer.querySelector('summary');
	const card = offer.querySelector('.dentall-home-offer__card');
	const close = offer.querySelector('.dentall-home-offer__close');
	const key = 'dentall_home_offer_dismissed_until';
	const week = 7 * 24 * 60 * 60 * 1000;
	const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
	const collapsed = { opacity: 0, transform: 'translateY(-50%) scale(0.06)' };
	const expanded = { opacity: 1, transform: 'translateY(-50%) scale(1)' };
	let movement;

	function animateCard(frames) {
		movement?.cancel();
		movement = reducedMotion.matches ? null : card.animate(frames, { duration: 250, easing: 'ease-in-out' });
	}

	function openOffer() {
		offer.open = true;
		card.inert = false;
		animateCard([collapsed, expanded]);
	}

	function closeOffer() {
		try {
			localStorage.setItem(key, String(Date.now() + week));
		} catch { /* 浏览器禁用存储时，本页仍可正常关闭及重开。 */ }
		if (card.contains(document.activeElement)) trigger.focus({ preventScroll: true });
		card.inert = true;
		animateCard([expanded, collapsed]);
		if (!movement) {
			offer.open = false;
			return;
		}
		movement.onfinish = () => {
			offer.open = false;
			trigger.animate([{ backgroundColor: 'var(--dentall-red-50)' }, { backgroundColor: 'var(--dentall-white)' }], 320);
		};
	}

	// Cookie 选择优先；只在等待它退出时观察状态，结束后立即解除。
	function autoOpen() {
		try {
			if (Number(localStorage.getItem(key)) > Date.now()) {
				observer.disconnect();
				return;
			}
		} catch { /* 无持久存储时按首次访问展示。 */ }
		if (document.querySelector('.cmplz-cookiebanner.cmplz-show:not(.cmplz-dismissed):not(.cmplz-hidden)')) {
			observer.observe(document.body, { subtree: true, childList: true, attributes: true, attributeFilter: ['class'] });
			return;
		}
		observer.disconnect();
		openOffer();
	}

	const observer = new MutationObserver(autoOpen);
	const timer = setTimeout(autoOpen, 2000);
	close.hidden = false;
	trigger.addEventListener('click', (event) => {
		event.preventDefault();
		clearTimeout(timer);
		observer.disconnect();
		if (offer.open && !card.inert) closeOffer();
		else openOffer();
	});
	close.addEventListener('click', closeOffer);
	document.addEventListener('keydown', (event) => {
		if (event.key === 'Escape' && !event.defaultPrevented && offer.open && !card.inert && getComputedStyle(trigger).visibility === 'visible') {
			closeOffer();
		}
	});
})();
