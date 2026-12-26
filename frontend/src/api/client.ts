/**
 * Thin typed REST client communicating exclusively with the pure PHP 8.4+ backend.
 */
export class ApiClient {
  private token: string | null;

  constructor() {
    this.token = localStorage.getItem('everrond_token');
  }

  public setToken(token: string | null): void {
    this.token = token;
    if (token) {
      localStorage.setItem('everrond_token', token);
    } else {
      localStorage.removeItem('everrond_token');
    }
  }

  public hasToken(): boolean {
    return this.token !== null && this.token.length > 0;
  }

  public async request<T>(method: string, path: string, body?: Record<string, unknown>): Promise<T> {
    const headers: Record<string, string> = {
      'Accept': 'application/json',
    };
    if (this.token) {
      headers['Authorization'] = `Bearer ${this.token}`;
    }
    if (body !== undefined) {
      headers['Content-Type'] = 'application/json';
    }

    const res = await fetch(`/api${path}`, {
      method,
      headers,
      body: body !== undefined ? JSON.stringify(body) : undefined,
    });

    const json = (await res.json()) as { ok: boolean; data?: T; error?: { code: string; message: string } };
    if (!res.ok || !json.ok) {
      throw new Error(json.error?.message || `HTTP ${res.status}`);
    }
    return (json.data ?? ({} as T));
  }

  public async uploadMedia(file: File, category: 'avatar' | 'faction_crest'): Promise<{ media_id: number }> {
    const form = new FormData();
    form.append('file', file);
    form.append('category', category);

    const headers: Record<string, string> = {};
    if (this.token) {
      headers['Authorization'] = `Bearer ${this.token}`;
    }

    const res = await fetch('/api/media/upload', {
      method: 'POST',
      headers,
      body: form,
    });
    const json = (await res.json()) as { ok: boolean; data?: { media_id: number }; error?: { message: string } };
    if (!res.ok || !json.ok || !json.data) {
      throw new Error(json.error?.message || 'Upload failed');
    }
    return json.data;
  }
}
