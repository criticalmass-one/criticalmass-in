<?php declare(strict_types=1);

namespace App\Criticalmass\Imagine\Rendition;

enum RenditionFileStatus
{
    /** Die Datei traegt nichts, was zu entfernen waere. */
    case Clean;

    /** Metadaten entfernt (im Probelauf: waeren entfernt worden). */
    case Stripped;

    /** Waehrend der Arbeit ersetzt, verschoben oder entfernt; nichts geschrieben. */
    case Changed;

    /** Nicht lesbar, beschaedigt oder nicht schreibbar; die Datei ist unveraendert. */
    case Failed;
}
