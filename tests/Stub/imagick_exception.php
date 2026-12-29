<?php declare(strict_types=1);

/*
 * Ein Platzhalter fuer ImagickException.
 *
 * Die Erweiterung ist in der Produktion installiert -- liip_imagine faehrt auf
 * `driver: imagick` -- und in der CI, lokal aber meist nicht. Ohne diesen
 * Platzhalter liesse sich die Behandlung eines Imagick-Fehlers dort nicht
 * pruefen. Ist Imagick geladen, bleibt die echte Klasse in Kraft.
 *
 * Die echte Klasse erbt ebenfalls von Exception; mehr braucht der
 * Subscriber nicht von ihr, er prueft nur den Typ.
 */
if (!class_exists('ImagickException', false)) {
    class ImagickException extends \Exception
    {
    }
}
