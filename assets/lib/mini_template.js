import { escapeHtml } from './safe_html';

// Vorlagen aus <template>-Elementen der Seite, in der Schreibweise von
// Handlebars. Handlebars selbst uebersetzt sie im Browser zu Code (new Function),
// was die Content-Security-Policy ohne 'unsafe-eval' nicht zulaesst. Gebraucht
// werden nur:
//   {{pfad.zum.wert}}            Wert, maskiert
//   {{helfer this}}              Ergebnis des Helfers, maskiert
//   {{#if pfad}} … {{/if}}       ohne Verschachtelung und ohne else
const CONDITION = /\{\{#if\s+([\w.]+)\s*\}\}([\s\S]*?)\{\{\/if\}\}/g;
const EXPRESSION = /\{\{\s*([\w.]+)(\s+this)?\s*\}\}/g;

const lookup = (data, path) => path
    .split('.')
    .reduce((value, key) => (value !== null && value !== undefined && Object.hasOwn(Object(value), key) ? value[key] : undefined), data);

const isFilled = (value) => (Array.isArray(value) ? value.length > 0 : Boolean(value));

/**
 * Liefert eine Funktion, die aus einem Datensatz den HTML-Text der Vorlage baut.
 */
export function compileTemplate(source, helpers = {}) {
    return (data) => source
        .replace(CONDITION, (match, path, content) => (isFilled(lookup(data, path)) ? content : ''))
        .replace(EXPRESSION, (match, name, withThis) => {
            if (!withThis) {
                return escapeHtml(lookup(data, name));
            }

            if (!Object.hasOwn(helpers, name)) {
                throw new Error(`Unbekannter Helfer in der Vorlage: ${name}`);
            }

            return escapeHtml(helpers[name](data));
        });
}
