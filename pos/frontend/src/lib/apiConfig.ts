const viteEnv = (import.meta as ImportMeta & { env?: Record<string, string | undefined>; PROD?: boolean }).env;
const isProd = Boolean(viteEnv?.PROD);

export const POS_API_URL =
  viteEnv?.VITE_POS_API_URL?.trim() ||
  (isProd
    ? '/pos/backend/public/api.php'
    : 'http://localhost/AURORA%20CINEMA/pos/backend/public/api.php');

