export type Method = 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE';
export type FieldErrors = Record<string, string>;

/** A refused request, with the server's message for each field. */
export class RequestError extends Error {
  readonly fields: FieldErrors;

  constructor(message: string, fields: FieldErrors = {}) {
    super(message);
    this.fields = fields;
  }
}

interface ErrorBody { message?: string; error?: string; errors?: Record<string, string[]> }

function messageFor(status: number, body: ErrorBody): string {
  if (status === 401 || status === 419) return 'Your session has ended. Reload the page and log in again.';
  if (status === 403 || status === 404) return 'You cannot do this anymore. Reload the page.';
  if (status === 422) return body.errors ? 'Not saved. Check the marked fields.' : body.error ?? body.message ?? 'Not saved.';
  if (status === 413) return 'The file is too large.';
  if (status === 429) return 'Too many attempts. Wait a minute and try again.';
  return 'Something went wrong and nothing was saved. Try again.';
}

export async function send<T>(method: Method, url: string, body?: unknown): Promise<T> {
  const isFile = body instanceof FormData;
  const init: RequestInit = {
    method,
    credentials: 'same-origin',
    headers: {
      Accept: 'application/json',
      // For a file the browser writes the type itself, with the boundary between the parts.
      ...(isFile ? {} : { 'Content-Type': 'application/json' }),
      'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '',
    },
  };
  if (body !== undefined) init.body = isFile ? body : JSON.stringify(body);

  let response: Response;
  try {
    response = await fetch(url, init);
  } catch {
    throw new RequestError('No connection. Nothing was saved. Try again.');
  }

  const data: unknown = await response.json().catch(() => null);
  if (!response.ok) {
    const error = (data ?? {}) as ErrorBody;
    const fields = Object.fromEntries(Object.entries(error.errors ?? {}).map(([name, messages]) => [name, messages[0] ?? '']));
    throw new RequestError(messageFor(response.status, error), fields);
  }

  return data as T;
}
