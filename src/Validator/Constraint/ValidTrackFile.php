<?php declare(strict_types=1);

namespace App\Validator\Constraint;

use App\Validator\ValidTrackFileValidator;
use Symfony\Component\Validator\Constraint;

/**
 * Prüft eine hochgeladene Track-Datei. FIT, TCX und gepackte Dateien werden vorher in
 * GPX umgewandelt, geprüft wird also immer das GPX, das später gespeichert wird.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD)]
class ValidTrackFile extends Constraint
{
    public const int MINIMUM_POINTS = 50;

    public string $unreadableMessage = 'Die {{ format }}-Datei konnte nicht gelesen werden: {{ reason }}';
    public string $noXmlMessage = 'Du hast leider eine ungültige Datei hochgeladen. Bitte lade einen Track als GPX-, FIT- oder TCX-Datei hoch, gern auch gepackt als .gz.';
    public string $noGpxStructureMessage = 'Die Struktur deiner hochgeladenen Datei ist offenbar defekt. Bitte überprüfe noch einmal, ob du wirklich die richtige Datei hochgeladen hast.';
    public string $notEnoughCoordsMessage = 'Deine Datei enthält leider zu wenige Koordinaten für eine sinnvolle Auswertung. Bitte lade eine Datei hoch, die mehr als {{ limit }} Koordinaten enthält.';
    public string $noLatitudeLongitudeMessage = 'Deine Datei enthält leider keine oder defekte Koordinaten.';
    public string $noDateTimeMessage = 'Deine hochgeladene Datei enthält leider keine oder defekte Zeitstempel. Bitte exportiere deinen Track so, dass die Zeitstempel erhalten bleiben.';

    public function __construct(?array $groups = null, mixed $payload = null)
    {
        parent::__construct(null, $groups, $payload);
    }

    public function validatedBy(): string
    {
        return ValidTrackFileValidator::class;
    }
}
