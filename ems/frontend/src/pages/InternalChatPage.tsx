import React, { useCallback, useState } from 'react';
import { User } from '../types';
import { API_BASE_URL } from '../services/apiClient';
import CommunicationWorkspace from '../components/CommunicationWorkspace';

export const InternalChatPage: React.FC<{ currentUser: User }> = ({ currentUser }) => {
  const [toast, setToast] = useState('');

  const notify = useCallback((message: string) => {
    setToast(message);
    window.setTimeout(() => setToast((cur) => (cur === message ? '' : cur)), 3200);
  }, []);

  return (
    <div className="relative sm:pr-24">
      {toast && (
        <div className="fixed bottom-5 right-5 z-[120] rounded-xl border border-slate-700 bg-slate-900 px-4 py-2.5 text-xs font-semibold text-white shadow-2xl">
          {toast}
        </div>
      )}
      <CommunicationWorkspace apiBase={API_BASE_URL} userId={currentUser.id} notify={notify} />
    </div>
  );
};
