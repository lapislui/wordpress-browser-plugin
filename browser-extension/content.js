async function getSession() {
  const data = await chrome.storage.local.get("clientReviewSession");
  return data.clientReviewSession || null;
}

function normalizeUrl(value) {
  return value.replace(/\/+$/, "");
}

function createRoot() {
  let root = document.getElementById("client-review-root");

  if (!root) {
    root = document.createElement("section");
    root.id = "client-review-root";
    document.body.appendChild(root);
  }

  return root;
}

async function apiRequest(session, path, options = {}) {
  const response = await fetch(`${session.serverUrl}${path}`, {
    ...options,
    headers: {
      "Content-Type": "application/json",
      Authorization: `Bearer ${session.token}`,
      ...(options.headers || {})
    }
  });

  const rawText = await response.text();
  let payload;

  try {
    payload = JSON.parse(rawText);
  } catch {
    throw new Error("Server returned a non-JSON response.");
  }

  if (!response.ok) {
    throw new Error(payload.error || "Request failed.");
  }

  return payload;
}

function escapeHtml(value) {
  return value
    .replaceAll("&", "&amp;")
    .replaceAll("<", "&lt;")
    .replaceAll(">", "&gt;");
}

function getWordPressPostId() {
  const bodyClasses = Array.from(document.body?.classList || []);
  const postClass = bodyClasses.find((className) => /^postid-\d+$/.test(className));
  const pageClass = bodyClasses.find((className) => /^page-id-\d+$/.test(className));
  const matched = postClass || pageClass;

  if (!matched) {
    return 0;
  }

  return Number(matched.split("-").pop() || 0);
}

function buildSelector(element) {
  const parts = [];
  let current = element;

  while (current && current.nodeType === Node.ELEMENT_NODE && parts.length < 5) {
    let part = current.tagName.toLowerCase();

    if (current.id) {
      part += `#${current.id}`;
      parts.unshift(part);
      break;
    }

    if (current.classList.length) {
      part += `.${Array.from(current.classList).slice(0, 2).join(".")}`;
    }

    parts.unshift(part);
    current = current.parentElement;
  }

  return parts.join(" > ");
}

function renderMessage(root, message, extra = "") {
  root.innerHTML = `
    <div class="cr-header"><strong>Client Review</strong></div>
    <div class="cr-body">
      <p>${message}</p>
      ${extra}
    </div>
  `;
}

function renderChanges(root, changes, selectionMode) {
  root.innerHTML = `
    <div class="cr-header">
      <strong>Client Review</strong><br />
      <small>${changes.length} feedback item(s) on this page</small>
    </div>
    <div class="cr-body">
      <button class="cr-select-button">${selectionMode ? "Cancel Selection" : "Select Element"}</button>
      <p class="cr-helper">Click Select Element, then click any heading, text, button, or image on the site to send feedback.</p>
      ${changes
        .map(
          (change) => `
            <article class="cr-change" data-change-id="${change.id}">
              <strong>${escapeHtml(change.postTitle)}</strong>
              <p>${escapeHtml(change.summary)}</p>
              ${
                change.elementFeedback
                  ? `
                    <div class="cr-element-meta">
                      <small>Element: ${escapeHtml(change.elementFeedback.textPreview)}</small><br />
                      <small>Selector: ${escapeHtml(change.elementFeedback.selector)}</small>
                    </div>
                  `
                  : ""
              }
              <small>Status: ${change.status}</small>
              <div class="cr-actions">
                <button data-action="approved">Approve</button>
                <button data-action="declined">Decline</button>
              </div>
              <form class="cr-comment-form">
                <textarea name="message" placeholder="Write a comment..."></textarea>
                <button type="submit">Send Comment</button>
              </form>
              <div>
                ${change.comments
                  .map(
                    (comment) => `
                      <div class="cr-comment">
                        <strong>${escapeHtml(comment.authorName)}</strong><br />
                        <small>${new Date(comment.createdAt).toLocaleString()}</small>
                        <p>${escapeHtml(comment.message)}</p>
                      </div>
                    `
                  )
                  .join("")}
              </div>
            </article>
          `
        )
        .join("")}
    </div>
  `;
}

let selectionMode = false;
let highlightedElement = null;
let currentRoot = null;
let currentSession = null;
let currentChanges = [];

function clearHighlight() {
  if (highlightedElement) {
    highlightedElement.style.outline = "";
    highlightedElement = null;
  }
}

function highlightElement(element) {
  clearHighlight();
  highlightedElement = element;
  highlightedElement.style.outline = "3px solid #3f8cff";
}

function isExtensionElement(target) {
  return target.closest("#client-review-root");
}

function handleMouseMove(event) {
  if (!selectionMode || isExtensionElement(event.target)) {
    return;
  }

  highlightElement(event.target);
}

async function submitElementFeedback(element) {
  if (!currentSession) {
    return;
  }

  const action = window.prompt(
    "Type: approve, decline, or change",
    "change"
  );

  if (!action) {
    return;
  }

  const normalizedAction = action.toLowerCase();
  const feedbackType =
    normalizedAction === "approve"
      ? "approved"
      : normalizedAction === "decline"
        ? "declined"
        : "change_requested";

  const message = window.prompt(
    "Write the feedback for this element",
    element.textContent?.trim() || "Please update this element."
  );

  if (!message) {
    return;
  }

  const payload = await apiRequest(currentSession, "/feedback/element", {
    method: "POST",
    body: JSON.stringify({
      siteUrl: normalizeUrl(currentSession.siteUrl),
      pageUrl: normalizeUrl(window.location.href),
      postId: getWordPressPostId(),
      postTitle: document.title || "Untitled Page",
      selector: buildSelector(element),
      textPreview: (element.textContent || element.getAttribute("alt") || element.tagName)
        .trim()
        .slice(0, 140),
      elementTag: element.tagName.toLowerCase(),
      pageTitle: document.title || "Untitled Page",
      feedbackType,
      message
    })
  });

  currentChanges = [payload.change, ...currentChanges];
  selectionMode = false;
  clearHighlight();
  renderChanges(currentRoot, currentChanges, selectionMode);
  attachPanelListeners();
}

async function handleClick(event) {
  if (!selectionMode || isExtensionElement(event.target)) {
    return;
  }

  event.preventDefault();
  event.stopPropagation();
  await submitElementFeedback(event.target);
}

function attachSelectionListeners() {
  document.addEventListener("mousemove", handleMouseMove, true);
  document.addEventListener("click", handleClick, true);
}

function attachPanelListeners() {
  const selectButton = currentRoot.querySelector(".cr-select-button");

  if (selectButton) {
    selectButton.addEventListener("click", () => {
      selectionMode = !selectionMode;
      if (!selectionMode) {
        clearHighlight();
      }
      renderChanges(currentRoot, currentChanges, selectionMode);
      attachPanelListeners();
    });
  }

  currentRoot.querySelectorAll("[data-action]").forEach((button) => {
    button.addEventListener("click", async () => {
      const changeId = button.closest("[data-change-id]").dataset.changeId;
      await apiRequest(currentSession, `/changes/${changeId}/decision`, {
        method: "POST",
        body: JSON.stringify({ decision: button.dataset.action })
      });
      await boot();
    });
  });

  currentRoot.querySelectorAll(".cr-comment-form").forEach((form) => {
    form.addEventListener("submit", async (event) => {
      event.preventDefault();
      const changeId = form.closest("[data-change-id]").dataset.changeId;
      const message = new FormData(form).get("message")?.toString().trim();

      if (!message) {
        return;
      }

      await apiRequest(currentSession, `/changes/${changeId}/comments`, {
        method: "POST",
        body: JSON.stringify({ message })
      });
      await boot();
    });
  });
}

async function boot() {
  currentRoot = createRoot();
  currentSession = await getSession();

  if (!currentSession) {
    renderMessage(currentRoot, "Login from the extension popup to review this page.");
    return;
  }

  if (!normalizeUrl(window.location.origin).startsWith(normalizeUrl(currentSession.siteUrl))) {
    renderMessage(currentRoot, "This page does not match the site configured in the extension.");
    return;
  }

  try {
    const payload = await apiRequest(
      currentSession,
      `/changes?siteUrl=${encodeURIComponent(normalizeUrl(currentSession.siteUrl))}&pageUrl=${encodeURIComponent(normalizeUrl(window.location.href))}`
    );
    currentChanges = payload.changes || [];
    renderChanges(currentRoot, currentChanges, selectionMode);
    attachPanelListeners();
  } catch (error) {
    renderMessage(currentRoot, `Could not load changes: ${error.message}`);
  }
}

attachSelectionListeners();
boot();
