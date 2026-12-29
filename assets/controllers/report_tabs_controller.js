import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['btn', 'panel'];

    connect() {
        const initial = this.element.dataset.activeTab || 'impact';
        this.open(initial);
    }

    select(event) {
        event.preventDefault();
        const tab = event.currentTarget.dataset.tab;
        if (tab) {
            this.open(tab);
        }
    }

    open(tab) {
        this.btnTargets.forEach((btn) => {
            btn.classList.toggle('is-active', btn.dataset.tab === tab);
            btn.setAttribute('aria-selected', btn.dataset.tab === tab ? 'true' : 'false');
        });
        this.panelTargets.forEach((panel) => {
            const active = panel.dataset.tab === tab;
            panel.hidden = !active;
            panel.classList.toggle('is-active', active);
        });
        this.element.dataset.activeTab = tab;
    }
}
