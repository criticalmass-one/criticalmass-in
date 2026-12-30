import { Controller } from '@hotwired/stimulus';
import { removeAllDrafts } from '../lib/route_draft.js';

/** Raeumt beim Abmelden die Entwuerfe des Routeneditors aus dem Speicher des Tabs. */
export default class extends Controller {
    forget() {
        removeAllDrafts();
    }
}
