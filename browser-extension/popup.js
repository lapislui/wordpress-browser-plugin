const form = document.getElementById("login-form");
const statusEl = document.getElementById("status");

function normalizeUrl(value) {
  return value.replace(/\/+$/, "");
}

async function parseApiResponse(response) {
  const rawText = await response.text();

  try {
    return JSON.parse(rawText);
  } catch {
    if (rawText.startsWith("<!DOCTYPE") || rawText.startsWith("<html")) {
      throw new Error(
        `Server returned HTML instead of JSON. Check that the React server is running at ${response.url}.`
      );
    }

    throw new Error(rawText || "Invalid server response.");
  }
}

async function saveSession(session) {
  await chrome.storage.local.set({ clientReviewSession: session });
}

form.addEventListener("submit", async (event) => {
  event.preventDefault();

  const serverUrl = normalizeUrl(document.getElementById("serverUrl").value.trim());
  const siteUrl = normalizeUrl(document.getElementById("siteUrl").value.trim());
  const email = document.getElementById("email").value.trim();
  const password = document.getElementById("password").value.trim();

  statusEl.textContent = "Logging in...";

  try {
    const response = await fetch(`${serverUrl}/auth/login`, {
      method: "POST",
      headers: {
        "Content-Type": "application/json"
      },
      body: JSON.stringify({
        siteUrl,
        email,
        password
      })
    });

    const payload = await parseApiResponse(response);

    if (!response.ok) {
      throw new Error(payload.error || "Login failed.");
    }

    await saveSession({
      serverUrl,
      siteUrl,
      token: payload.token,
      user: payload.user
    });

    statusEl.textContent = `Logged in as ${payload.user.displayName}`;
  } catch (error) {
    statusEl.textContent = error.message;
  }
});
