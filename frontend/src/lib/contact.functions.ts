// The home page "Get in touch" form (served by Laravel under /api/fn/).
import { serverFn } from "./server-fn";

export type ContactResult = { ok: true } | { ok: false; errors: Record<string, string> };

export const submitContactForm = serverFn<{ name: string; email: string; turnstileToken?: string }, ContactResult>(
  "submitContactForm",
  "POST",
);
