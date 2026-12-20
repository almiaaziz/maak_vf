import { Controller } from '@hotwired/stimulus';

/*
 * Handles add/remove rows for Symfony CollectionType fields using data-prototype.
 */
export default class extends Controller {
    static targets = ['list'];
    static values = {
        index: Number,
        prototype: String,
    };

    add(event) {
        event.preventDefault();
        const itemHtml = this.prototypeValue.replace(/__name__/g, String(this.indexValue));
        this.indexValue += 1;

        const row = document.createElement('div');
        row.className = 'repeater-row';
        row.dataset.collectionRow = '';
        row.innerHTML = `${itemHtml}<button type="button" class="button button-sm button-danger-outline" data-action="click->collection#remove">Remove</button>`;

        this.listTarget.appendChild(row);
        row.querySelector('input, textarea')?.focus();
    }

    remove(event) {
        event.preventDefault();
        const row = event.currentTarget.closest('[data-collection-row]');
        if (row) {
            row.remove();
        }
    }
}
