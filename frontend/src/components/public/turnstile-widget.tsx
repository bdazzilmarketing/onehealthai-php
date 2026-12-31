import { useCallback, useEffect, useRef, useState, type ReactNode } from "react";

import { loadTurnstileScript, loadTurnstileSiteKey } from "@/lib/turnstile";

export type TurnstileAction = "calculator" | "contact" | "ai" | "signin" | "password" | "account";

export type TurnstileState =
  /** The check is off on this server: send the form without a token. */
  | { status: "off" }
  | { status: "loading" }
  | { status: "ready"; token: string | null }
  | { status: "error" };

type Props = {
  /** Which form this is; the server only accepts a token made for the same form. */
  action: TurnstileAction;
  /** "interaction-only" keeps the widget hidden unless Cloudflare needs the visitor to act. */
  appearance?: "always" | "interaction-only" | undefined;
  theme?: "dark" | "light" | undefined;
  /** Change this number to get a fresh token (each token works once). */
  resetKey: number;
  onChange: (state: TurnstileState) => void;
  className?: string | undefined;
};

/** Cloudflare Turnstile widget. Renders nothing while the check is off. */
export function TurnstileWidget({ action, appearance = "always", theme = "dark", resetKey, onChange, className }: Props) {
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
          theme,
          appearance,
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
  }, [action, appearance, theme]);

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

/** The server's answer when the bot check is missing or failed. */
export const TURNSTILE_REQUIRED = "TURNSTILE_REQUIRED";

/** Must match App\\Security\\Turnstile::MESSAGE on the server. */
export const TURNSTILE_MESSAGE = "Please complete the security check and try again.";

/**
 * A Turnstile widget plus its state for one form.
 * - `required()`: the token for a form that needs a fresh check, or an error to show.
 * - `optional()`: the token if one is ready (steps that also accept the human pass).
 * - `done()`: call after each request; a token works once.
 */
export function useTurnstile(
  action: TurnstileAction,
  options: { appearance?: "always" | "interaction-only"; className?: string; theme?: "dark" | "light" } = {},
): {
  widget: ReactNode;
  required: () => { token?: string; error?: string };
  optional: () => string | undefined;
  headers: () => Record<string, string>;
  done: () => void;
} {
  const [state, setState] = useState<TurnstileState>({ status: "loading" });
  const [resetKey, setResetKey] = useState(0);
  const stateRef = useRef(state);
  stateRef.current = state;

  const optional = useCallback(() => {
    const current = stateRef.current;
    return current.status === "ready" && current.token ? current.token : undefined;
  }, []);

  return {
    widget: (
      <TurnstileWidget
        action={action}
        appearance={options.appearance}
        theme={options.theme}
        resetKey={resetKey}
        onChange={setState}
        className={options.className}
      />
    ),
    required: () => turnstileToken(stateRef.current),
    optional,
    headers: () => {
      const token = optional();
      return token ? { "X-Turnstile-Token": token } : {};
    },
    done: () => setResetKey((n) => n + 1),
  };
}
