import { Controller } from '@hotwired/stimulus';

/*
 * Intercepts destructive/status POST forms and asks for confirmation via a native <dialog>.
 */
export default class extends Controller {
    static targets = ['dialog', 'title', 'message', 'confirmButton'];

    connect() {
        this.pendingForm = null;
    }

    confirm(event) {
        const form = event.currentTarget;
        if (form.dataset.confirmed === '1') {
            return;
        }

        event.preventDefault();
        this.pendingForm = form;

        this.titleTarget.textContent = form.dataset.confirmTitle || 'Confirm action';
        this.messageTarget.textContent = form.dataset.confirmMessage || 'Are you sure you want to continue?';
        this.confirmButtonTarget.textContent = form.dataset.confirmLabel || 'Confirm';

        if (form.dataset.confirmVariant === 'danger') {
            this.confirmButtonTarget.className = 'button button-danger';
        } else {
            this.confirmButtonTarget.className = 'button button-primary';
        }

        if (typeof this.dialogTarget.showModal === 'function') {
            this.dialogTarget.showModal();
        } else if (window.confirm(this.messageTarget.textContent)) {
            this.submitPending();
        }
    }

    proceed() {
        this.dialogTarget.close();
        this.submitPending();
    }

    cancel() {
        this.pendingForm = null;
        this.dialogTarget.close();
    }

    submitPending() {
        if (!this.pendingForm) {
            return;
        }
        const form = this.pendingForm;
        this.pendingForm = null;
        form.dataset.confirmed = '1';
        form.requestSubmit ? form.requestSubmit() : form.submit();
    }
}
