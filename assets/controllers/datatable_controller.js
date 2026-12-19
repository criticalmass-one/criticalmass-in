import { Controller } from '@hotwired/stimulus';
import DataTable from 'datatables.net-bs5';

// Erst holen, wenn die Seite das braucht: Dieser Controller zieht
// DataTables herein, und das gehoert nicht in jede Seite, die es nie
// benutzt.
//
// Die Schreibweise ist vorgegeben — der lazy-controller-loader
// erkennt genau diesen einzeiligen Kommentar.
/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static values = {
        paging: { type: Boolean, default: false },
        searching: { type: Boolean, default: false },
        // Anfangssortierung im DataTables-Format, z. B. [[2, "desc"]]. Leer
        // heisst: die Reihenfolge vom Server behalten. Ohne diese Vorgabe
        // sortiert DataTables beim Laden nach der ersten Spalte aufsteigend.
        order: { type: Array, default: [] }
    }

    // DataTables verschiebt die Tabelle in einen eigenen Rahmen. Stimulus sieht
    // das als Entfernen und Wiedereinfuegen und ruft disconnect() und connect()
    // auf. Wer dann zerstoert und neu aufbaut, verschiebt die Tabelle erneut —
    // eine Endlosschleife, in der die Seite einfror (Promotion-Seiten).
    connect() {
        if (DataTable.isDataTable(this.element)) {
            return;
        }

        this.dataTable = new DataTable(this.element, {
            paging: this.pagingValue,
            searching: this.searchingValue,
            order: this.orderValue
        });
    }

    disconnect() {
        // Nur aufraeumen, wenn die Tabelle wirklich aus dem Dokument ist — nicht
        // beim Verschieben in den DataTables-Rahmen.
        if (this.dataTable && !this.element.isConnected) {
            this.dataTable.destroy();
            this.dataTable = null;
        }
    }
}
