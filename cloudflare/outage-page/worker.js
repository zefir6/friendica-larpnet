// Outage page served by Cloudflare when nginx, Traefik or the tunnel is down.
import PAGE from "./outage.html";

// Not 503: nginx sends its own maintenance pages (larpnet-config/maintenance)
// with that status, and those must get through.
const DOWN = new Set([502, 504, 520, 521, 522, 523, 524, 525, 526, 530]);

export default {
  async fetch(request) {
    const response = await fetch(request);

    // Apps, federation and scripts keep the original error.
    const wantsPage =
      (request.method === "GET" || request.method === "HEAD") &&
      (request.headers.get("Accept") || "").includes("text/html");
    if (!wantsPage || !DOWN.has(response.status)) {
      return response;
    }

    return new Response(request.method === "HEAD" ? null : PAGE, {
      status: 503,
      headers: {
        "Content-Type": "text/html; charset=utf-8",
        "Cache-Control": "no-store",
        "Retry-After": "60",
        "X-Robots-Tag": "noindex",
        "X-Larpnet-Outage": String(response.status),
      },
    });
  },
};
