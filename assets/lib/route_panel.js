// Das Bedienfeld des Routeneditors schwebt ueber der Karte und waechst, nachdem
// eingepasst wurde: um die Meldungszeile, das Hoehenprofil. Auf schmalen Schirmen
// liegt es ueber der ganzen Breite und verdeckt dann, was eben noch frei war.
//
// Ohne Dokument und ohne Leaflet, damit es sich pruefen laesst; der Controller
// misst und passt ein.

// So viele Pixel darf die Route ueber den freien Teil hinausragen, ohne als verdeckt zu gelten.
const SLACK = 2;

/**
 * Ob die Route ganz im freien Teil der Karte liegt.
 *
 * @param {{left: number, top: number, right: number, bottom: number}} box die Route in Pixeln der Karte
 * @param {{left: number, top: number, right: number, bottom: number}} free der freie Teil
 */
export function inside(box, free) {
    return box.left >= free.left - SLACK && box.top >= free.top - SLACK
        && box.right <= free.right + SLACK && box.bottom <= free.bottom + SLACK;
}

/**
 * Ob neu eingepasst werden soll: Die Route lag ganz im freien Teil, und seit das Feld
 * gewachsen ist, tut sie es nicht mehr. Wer selbst naeher herangegangen ist (die Route
 * ragte schon vorher hinaus), behaelt seinen Ausschnitt.
 *
 * @param {object} box die Route in Pixeln der Karte
 * @param {object} before der freie Teil vor der Aenderung des Feldes
 * @param {object} after der freie Teil danach
 */
export function coveredByPanel(box, before, after) {
    return inside(box, before) && !inside(box, after);
}
