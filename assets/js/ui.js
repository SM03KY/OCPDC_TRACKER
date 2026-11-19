// Shared modal and notification behaviour.
//
// Every dialog in the shell is a fixed overlay that is shown by removing `hidden` and adding
// `flex`, and hidden the other way round. These helpers keep that convention in one place, and
// give a single notice surface so a failure is reported consistently.

export function openModal(id) {
    const element = document.getElementById(id);
    if (!element) return null;
    element.classList.remove("hidden");
    element.classList.add("flex");
    return element;
}

export function closeModal(id) {
    const element = document.getElementById(id);
    if (!element) return null;
    element.classList.add("hidden");
    element.classList.remove("flex");
    return element;
}

export function isModalOpen(id) {
    const element = document.getElementById(id);
    return !!element && !element.classList.contains("hidden");
}

/** Surfaces a message to the user. Kept behind one function so it is easy to change later. */
export function notify(message) {
    if (message) window.alert(message);
}

/** Shows an inline error element with a message, or hides it when the message is empty. */
export function setInlineError(id, message) {
    const element = document.getElementById(id);
    if (!element) return;
    if (message) {
        element.textContent = message;
        element.classList.remove("hidden");
    } else {
        element.textContent = "";
        element.classList.add("hidden");
    }
}
