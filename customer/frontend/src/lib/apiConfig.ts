const viteEnv = (import.meta as ImportMeta & { env?: Record<string, string | undefined>; PROD?: boolean }).env;
const isProd = Boolean(viteEnv?.PROD);

const localBackendOrigin =
  typeof window !== 'undefined'
    ? `${window.location.protocol}//${window.location.hostname}`
    : 'http://localhost';

export const CUSTOMER_BACKEND_ORIGIN =
  viteEnv?.VITE_BACKEND_ORIGIN?.trim() ||
  (isProd && typeof window !== 'undefined' ? window.location.origin : localBackendOrigin);

export const CUSTOMER_API_URL =
  viteEnv?.VITE_CUSTOMER_API_URL?.trim() ||
  (isProd
    ? '/customer/backend/public/api.php'
    : `${localBackendOrigin}/AURORA%20CINEMA/customer/backend/public/api.php`);

