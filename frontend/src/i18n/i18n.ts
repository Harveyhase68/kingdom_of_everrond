import { ApiClient } from '../api/client';

/**
 * Dynamic JSON locale loader supporting arbitrary languages without frontend rebuilds.
 */
export class I18n {
  private locale: string;
  private dict: Record<string, string> = {};

  constructor(private readonly api: ApiClient) {
    this.locale = localStorage.getItem('everrond_locale') || 'en';
  }

  public currentLocale(): string {
    return this.locale;
  }

  public async load(lang?: string): Promise<void> {
    const target = (lang || this.locale || 'en').toLowerCase();
    this.locale = target;
    localStorage.setItem('everrond_locale', target);

    try {
      const res = await this.api.request<{ locale: string; messages: Record<string, string> }>('GET', `/locales/${encodeURIComponent(target)}`);
      this.dict = res.messages || {};
    } catch {
      this.dict = {};
    }
  }

  public t(key: string, fallback?: string): string {
    return this.dict[key] || fallback || key;
  }
}
