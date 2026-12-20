import { Controller } from '@hotwired/stimulus';

/*
 * Toggles inline forms (rename section, add lesson, edit lesson) cleanly.
 */
export default class extends Controller {
    static targets = ['panel'];

    toggle(event) {
        if (event) {
            event.preventDefault();
        }
        const isHidden = this.panelTarget.hidden;
        this.panelTarget.hidden = !isHidden;

        const trigger = event?.currentTarget;
        if (trigger && trigger.hasAttribute('aria-expanded')) {
            trigger.setAttribute('aria-expanded', String(isHidden));
        }
    }
}
