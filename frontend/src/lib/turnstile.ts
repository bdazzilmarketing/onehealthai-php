// Cloudflare Turnstile bot check for the public forms. The site key comes
// from the server (GET /api/fn/getTurnstileConfig); while it is null the check
// is off and no Cloudflare script is loaded.
import { serverFn } from "./server-fn";

const getTurnstileConfig = serverFn<undefined, { siteKey: string | null }>("getTurnstileConfig", "GET");

const SCRIPT_URL = "https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit";

export type TurnstileApi = {
  render: (element: HTMLElement, options: Record<string, unknown>) => string;
  reset: (widgetId: string) => void;
  remove: (widgetId: string) => void;
};

declare global {
  interface Window {
    turnstile?: TurnstileApi;
  }
}

let siteKeyPromise: Promise<string | null> | null = null;

export function loadTurnstileSiteKey(): Promise<string | null> {
  siteKeyPromise ??= getTurnstileConfig()
    .then((config) => config.siteKey || null)
    .catch(() => {
      siteKeyPromise = null;
      return null;
    });
  return siteKeyPromise;
}

let scriptPromise: Promise<TurnstileApi> | null = null;

export function loadTurnstileScript(): Promise<TurnstileApi> {
  if (window.turnstile) return Promise.resolve(window.turnstile);
  scriptPromise ??= new Promise<TurnstileApi>((resolve, reject) => {
    const script = document.createElement("script");
    script.src = SCRIPT_URL;
    script.async = true;
    script.onload = () => (window.turnstile ? resolve(window.turnstile) : reject(new Error("Turnstile unavailable")));
    script.onerror = () => {
      scriptPromise = null;
      script.remove();
      reject(new Error("Turnstile unavailable"));
    };
    document.head.appendChild(script);
  });
  return scriptPromise;
}
