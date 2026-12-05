import { ApiError } from "./api";

/** Turns API validation errors into react-hook-form errors; returns the general message for a toast. */
export function applyApiErrors(e: unknown, setError: (field: never, err: { message: string }) => void): string {
  if (e instanceof ApiError) {
    for (const [field, msgs] of Object.entries(e.errors)) setError(field as never, { message: msgs[0] });
    return e.message;
  }
  return e instanceof Error ? e.message : "Something went wrong.";
}

export function errorMessage(e: unknown): string {
  return e instanceof Error ? e.message : "Something went wrong.";
}
