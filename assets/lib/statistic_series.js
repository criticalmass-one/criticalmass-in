// Die Reihen der Statistik-Diagramme.

/** Aelteste Monate zuerst, damit die Zeit im Diagramm von links nach rechts laeuft. */
export function monthsInOrder(months) {
    return [...months].sort();
}

/** 0 heisst hier: nicht geschaetzt. Im Diagramm ist das eine Luecke, kein Punkt auf der Nulllinie. */
export function measuredValue(value) {
    const number = Number(value);

    return Number.isFinite(number) && number > 0 ? number : null;
}
