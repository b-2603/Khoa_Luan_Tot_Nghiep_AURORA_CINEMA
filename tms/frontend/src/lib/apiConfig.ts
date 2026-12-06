const viteEnv = (import.meta as ImportMeta & { env?: Record<string, string | undefined>; PROD?: boolean }).env;
const isProd = Boolean(viteEnv?.PROD);

export const TMS_API_BASE =
  viteEnv?.VITE_TMS_API_URL?.trim() ||
  (isProd
    ? '/tms/backend/public/api.php'
    : 'http://localhost/AURORA%20CINEMA/tms/backend/public/api.php');

export const CUSTOMER_WEB_URL =
  viteEnv?.VITE_CUSTOMER_WEB_URL?.trim() ||
  (isProd ? '/' : 'http://localhost:3000');

