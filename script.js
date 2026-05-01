document.addEventListener("DOMContentLoaded", () => {
    const notices = document.querySelectorAll(".notice");
    notices.forEach((n) => {
        setTimeout(() => {
            n.style.transition = "opacity 0.4s";
            n.style.opacity = "0.1";
        }, 5000);
    });

    const map = typeof postiDisponibiliMap === "object" && postiDisponibiliMap !== null
        ? postiDisponibiliMap
        : {};
    const seatSelects = document.querySelectorAll(".seat-select");
    seatSelects.forEach((select) => {
        const projectionId = select.dataset.proiezioneId;
        const seats = map[projectionId] || map[String(projectionId)] || [];

        seats.forEach((seat) => {
            const option = document.createElement("option");
            option.value = String(seat.id);
            option.textContent = seat.label;
            select.appendChild(option);
        });

        if (seats.length === 0) {
            const option = document.createElement("option");
            option.value = "";
            option.textContent = "Nessun posto disponibile";
            select.appendChild(option);
            select.disabled = true;
        }
    });
});
