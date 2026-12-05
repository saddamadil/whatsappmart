import { api, type Envelope } from "@/lib/api";
import type { Admin } from "@/types/api";

export const authService = {
  me: () => api<Envelope<Admin>>("/auth/me").then((r) => r.data),
  login: (input: { email: string; password: string; remember?: boolean }) =>
    api<Envelope<Admin>>("/auth/login", { method: "POST", body: input }).then((r) => r.data),
  logout: () => api<Envelope<{ logged_out: boolean }>>("/auth/logout", { method: "POST" }),
};
