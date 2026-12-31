import { useEffect, useRef, useState } from "react";

import { loadTurnstileScript, loadTurnstileSiteKey } from "@/lib/turnstile";

export type TurnstileState =
  /** The check is off on this server: send the form without a token. */
  | { status: "off" }
  | { status: "loading" }
  | { status: "ready"; token: string | null }
  | { status: "error" };

type Props = {
  /** Which form this is; the server only accepts a token made for the same form. */
  action: "calculator" | "contact";
  /** Change this number to get a fresh token (each token works once). */
  resetKey: number;
  onChange: (state: TurnstileState) => void;
  className?: string;
};

/** Cloudflare Turnstile widget. Renders nothing while the check is off. */
export function TurnstileWidget({ action, resetKey, onChange, className }: Props) {
  const container = useRef<HTMLDivElement>(null);
  const widgetId = useRef<string | null>(null);
  const onChangeRef = useRef(onChange);
  onChangeRef.current = onChange;
  const [enabled, setEnabled] = useState(false);

  useEffect(() => {
    let cancelled = false;
    onChangeRef.current({ status: "loading" });
    (async () => {
      const siteKey = await loadTurnstileSiteKey();
      if (cancelled) return;
      if (!siteKey) {
        onChangeRef.current({ status: "off" });
        return;
      }
      setEnabled(true);
      try {
        const turnstile = await loadTurnstileScript();
        if (cancelled || !container.current) return;
        widgetId.current = turnstile.render(container.current, {
          sitekey: siteKey,
          action,
          theme: "dark",
          size: "flexible",
          callback: (token: string) => onChangeRef.current({ status: "ready", token }),
          "expired-callback": () => onChangeRef.current({ status: "ready", token: null }),
          "error-callback": () => {
            onChangeRef.current({ status: "error" });
            return true;
          },
        });
        onChangeRef.current({ status: "ready", token: null });
      } catch {
        if (!cancelled) onChangeRef.current({ status: "error" });
      }
    })();
    return () => {
      cancelled = true;
      if (widgetId.current && window.turnstile) window.turnstile.remove(widgetId.current);
      widgetId.current = null;
    };
  }, [action]);

  useEffect(() => {
    if (resetKey === 0 || !widgetId.current || !window.turnstile) return;
    window.turnstile.reset(widgetId.current);
    onChangeRef.current({ status: "ready", token: null });
  }, [resetKey]);

  if (!enabled) return null;
  return <div ref={container} className={className} />;
}

/** The token to send, or a message to show when the form cannot be sent yet. */
export function turnstileToken(state: TurnstileState): { token?: string; error?: string } {
  if (state.status === "off") return {};
  if (state.status === "ready" && state.token) return { token: state.token };
  if (state.status === "error") {
    return { error: "The security check could not load. Please refresh the page and try again." };
  }
  return { error: "Please complete the security check first." };
}
