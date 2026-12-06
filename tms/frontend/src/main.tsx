import React from 'react';
import ReactDOM from 'react-dom/client';
import App from './App';
import './index.css';

const baseUrl = ((import.meta as ImportMeta & { env?: Record<string, string | undefined> }).env?.BASE_URL) || '/';
document.documentElement.style.setProperty('--tms-cinema-bg', `url('${baseUrl}cinema-bg.jpg')`);
document.documentElement.style.setProperty('--tms-aurora-logo', `url('${baseUrl}aurora-logo.svg')`);

ReactDOM.createRoot(document.getElementById('root')!).render(
  <React.StrictMode>
    <App />
  </React.StrictMode>
);
