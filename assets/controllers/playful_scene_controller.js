import { Controller } from '@hotwired/stimulus';

/*
 * Lightweight mouse-move parallax and pointer-draggable stickers for the MAAK
 * playful 3D storybook scene. Zero external libraries; respects reduced motion.
 */
export default class extends Controller {
    static targets = ['parallax', 'sticker'];

    connect() {
        this.reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        this.rafId = null;
        this.pointerX = 0;
        this.pointerY = 0;
        this.activeSticker = null;
        this.dragStart = { x: 0, y: 0, originX: 0, originY: 0 };

        this.onScenePointerMove = this.handleSceneMove.bind(this);
        this.onScenePointerLeave = this.resetParallax.bind(this);
        this.onStickerPointerDown = this.handleStickerDown.bind(this);
        this.onWindowPointerMove = this.handleStickerMove.bind(this);
        this.onWindowPointerUp = this.handleStickerUp.bind(this);
        this.onStickerKeyDown = this.handleStickerKeyDown.bind(this);

        if (!this.reducedMotion && window.matchMedia('(pointer: fine)').matches) {
            this.element.addEventListener('pointermove', this.onScenePointerMove, { passive: true });
            this.element.addEventListener('pointerleave', this.onScenePointerLeave, { passive: true });
        }

        this.stickerTargets.forEach((sticker) => {
            sticker.dataset.offsetX = sticker.dataset.offsetX || '0';
            sticker.dataset.offsetY = sticker.dataset.offsetY || '0';
            sticker.addEventListener('pointerdown', this.onStickerPointerDown);
            sticker.addEventListener('keydown', this.onStickerKeyDown);
        });
    }

    disconnect() {
        if (this.rafId !== null) {
            cancelAnimationFrame(this.rafId);
            this.rafId = null;
        }
        this.element.removeEventListener('pointermove', this.onScenePointerMove);
        this.element.removeEventListener('pointerleave', this.onScenePointerLeave);
        window.removeEventListener('pointermove', this.onWindowPointerMove);
        window.removeEventListener('pointerup', this.onWindowPointerUp);

        this.stickerTargets.forEach((sticker) => {
            sticker.removeEventListener('pointerdown', this.onStickerPointerDown);
            sticker.removeEventListener('keydown', this.onStickerKeyDown);
        });
    }

    handleSceneMove(event) {
        if (this.activeSticker) {
            return;
        }
        const rect = this.element.getBoundingClientRect();
        if (rect.width === 0 || rect.height === 0) {
            return;
        }

        this.pointerX = ((event.clientX - rect.left) / rect.width) * 2 - 1;
        this.pointerY = ((event.clientY - rect.top) / rect.height) * 2 - 1;

        if (this.rafId === null) {
            this.rafId = requestAnimationFrame(() => {
                this.applyParallax();
                this.rafId = null;
            });
        }
    }

    applyParallax() {
        this.parallaxTargets.forEach((el) => {
            const depth = Number(el.dataset.parallaxDepth || 12);
            const tx = (this.pointerX * depth).toFixed(2);
            const ty = (this.pointerY * depth).toFixed(2);
            el.style.setProperty('--parallax-x', `${tx}px`);
            el.style.setProperty('--parallax-y', `${ty}px`);
        });
    }

    resetParallax() {
        this.parallaxTargets.forEach((el) => {
            el.style.setProperty('--parallax-x', '0px');
            el.style.setProperty('--parallax-y', '0px');
        });
    }

    handleStickerDown(event) {
        if (event.button !== undefined && event.button !== 0) {
            return;
        }
        event.preventDefault();
        const sticker = event.currentTarget;
        this.activeSticker = sticker;
        sticker.classList.add('is-dragging');
        sticker.setPointerCapture?.(event.pointerId);

        this.dragStart = {
            x: event.clientX,
            y: event.clientY,
            originX: Number(sticker.dataset.offsetX || 0),
            originY: Number(sticker.dataset.offsetY || 0),
        };

        window.addEventListener('pointermove', this.onWindowPointerMove);
        window.addEventListener('pointerup', this.onWindowPointerUp, { once: true });
    }

    handleStickerMove(event) {
        if (!this.activeSticker) {
            return;
        }
        const dx = event.clientX - this.dragStart.x;
        const dy = event.clientY - this.dragStart.y;
        const nextX = Math.max(-120, Math.min(120, this.dragStart.originX + dx));
        const nextY = Math.max(-90, Math.min(90, this.dragStart.originY + dy));

        this.setStickerOffset(this.activeSticker, nextX, nextY);
    }

    handleStickerUp() {
        if (this.activeSticker) {
            this.activeSticker.classList.remove('is-dragging');
            this.activeSticker = null;
        }
        window.removeEventListener('pointermove', this.onWindowPointerMove);
    }

    handleStickerKeyDown(event) {
        const sticker = event.currentTarget;
        const step = event.shiftKey ? 18 : 8;
        let x = Number(sticker.dataset.offsetX || 0);
        let y = Number(sticker.dataset.offsetY || 0);

        if (event.key === 'ArrowLeft') x -= step;
        else if (event.key === 'ArrowRight') x += step;
        else if (event.key === 'ArrowUp') y -= step;
        else if (event.key === 'ArrowDown') y += step;
        else if (event.key === 'Escape' || event.key === 'Enter') {
            x = 0;
            y = 0;
        } else {
            return;
        }

        event.preventDefault();
        this.setStickerOffset(
            sticker,
            Math.max(-120, Math.min(120, x)),
            Math.max(-90, Math.min(90, y)),
        );
    }

    setStickerOffset(sticker, x, y) {
        sticker.dataset.offsetX = String(x);
        sticker.dataset.offsetY = String(y);
        sticker.style.setProperty('--drag-x', `${x}px`);
        sticker.style.setProperty('--drag-y', `${y}px`);
    }
}
