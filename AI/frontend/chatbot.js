/*
 * Minimal standalone chat client (chatbot.php has its own full UI).
 * Talks only to chat_api.php; the page must define window.CSRF_TOKEN.
 */
async function sendMessage() {
    const input = document.getElementById("message");
    const text = input.value.trim();
    if (!text) {
        return;
    }
    addMessage(text, "user-message");
    input.value = "";

    let reply;
    try {
        const response = await fetch("chat_api.php", {
            method: "POST",
            credentials: "same-origin",
            headers: {
                "Content-Type": "application/json",
                "X-CSRF-Token": window.CSRF_TOKEN || ""
            },
            body: JSON.stringify({ message: text })
        });
        const data = await response.json().catch(() => ({}));
        reply = data.reply || data.error || "The assistant did not respond. Please try again.";
    } catch (e) {
        reply = "I couldn't reach StudentLancer right now. Check your connection and try again.";
    }
    addMessage(reply, "bot-message");
}

function addMessage(text, className) {
    const div = document.createElement("div");
    div.className = className;
    // textContent + pre-wrap: never inject model output as HTML
    div.style.whiteSpace = "pre-wrap";
    div.textContent = text;
    document.getElementById("chat-messages").appendChild(div);
}
