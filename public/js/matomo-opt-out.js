/*
 * Widerspruch gegen die Reichweitenmessung auf den Datenschutzseiten. Ersetzt das
 * Skript, das Matomo dafür dynamisch ausliefert; Texte, Aufbau und Befehle an den
 * Tracker sind dieselben (optUserOut / forgetUserOptOut).
 */
(function () {
    'use strict';

    var container = document.getElementById('matomo-opt-out');

    if (!container) {
        return;
    }

    var paragraph = function (text, isError) {
        var node = document.createElement('p');
        node.textContent = text;

        if (isError) {
            node.style.color = 'red';
            node.style.fontWeight = 'bold';
        }

        return node;
    };

    var render = function (isTracked) {
        container.textContent = '';

        if (!navigator.cookieEnabled) {
            container.appendChild(paragraph('Die Tracking opt-out Funktion benötigt aktivierte Cookies.', true));

            return;
        }

        container.appendChild(paragraph(isTracked
            ? 'Sie haben die Möglichkeit zu verhindern, dass von Ihnen hier getätigte Aktionen analysiert und verknüpft werden. Dies wird Ihre Privatsphäre schützen, aber wird auch den Besitzer daran hindern, aus Ihren Aktionen zu lernen und die Bedienbarkeit für Sie und andere Benutzer zu verbessern.'
            : 'Opt-out abgeschlossen; Ihre Besuche auf dieser Webseite werden nicht vom Webanalysetool erfasst. Bitte beachten Sie, dass auch der Matomo-Deaktivierungs-Cookie dieser Webseite gelöscht wird, wenn Sie die in Ihrem Browser abgelegten Cookies entfernen. Außerdem müssen Sie, wenn Sie einen anderen Computer oder einen anderen Webbrowser verwenden, die Deaktivierungsprozedur nochmals absolvieren.'));

        var checkbox = document.createElement('input');
        checkbox.type = 'checkbox';
        checkbox.id = 'trackVisits';
        checkbox.checked = isTracked;
        checkbox.addEventListener('click', function () {
            window._paq.push([isTracked ? 'optUserOut' : 'forgetUserOptOut']);
            render(!isTracked);
        });

        var text = document.createElement('strong');
        text.textContent = isTracked
            ? 'Ihr Besuch dieser Webseite wird aktuell von der Matomo Webanalyse erfasst. Diese Checkbox abwählen für Opt-Out.'
            : 'Ihr Besuch dieser Webseite wird aktuell von der Matomo Webanalyse nicht erfasst. Diese Checkbox aktivieren für Opt-In.';

        var label = document.createElement('label');
        label.htmlFor = checkbox.id;
        label.appendChild(text);

        container.appendChild(checkbox);
        container.appendChild(label);
    };

    // Matomo ruft die Funktion auf, sobald der Tracker geladen ist (this = Tracker).
    window._paq = window._paq || [];
    window._paq.push([function () {
        render(!this.isUserOptedOut());
    }]);
})();
