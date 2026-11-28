import { defineStore } from 'pinia';
import { ref } from 'vue';
import api from '../utils/api';

interface SessionUser {
  id: number;
  user_id: number | null;
  user_color: string;
  display_name: string;
  joined_at: string | null;
  last_ping_at: string | null;
}

interface SessionPayload {
  id: number;
  template_id: number;
  session_token: string;
  created_by: number | null;
  expires_at: string | null;
  session_users?: SessionUser[];
}

export const useSessionStore = defineStore('session', () => {
  const sessionToken = ref<string | null>(null);
  const session = ref<SessionPayload | null>(null);
  const users = ref<SessionUser[]>([]);
  const me = ref<SessionUser | null>(null);
  const isLoading = ref(false);
  const isJoined = ref(false);

  async function createForTemplate(templateId: number) {
    isLoading.value = true;
    try {
      const { data } = await api.post('/api/editor/sessions', { template_id: templateId });
      sessionToken.value = data.session_token;
      session.value = null;
      users.value = [];
      me.value = null;
      isJoined.value = false;
      return data.session_token as string;
    } finally {
      isLoading.value = false;
    }
  }

  async function load(token: string) {
    isLoading.value = true;
    try {
      const { data } = await api.get(`/api/editor/sessions/${token}`);
      sessionToken.value = token;
      session.value = data;
      users.value = data.session_users ?? [];
      return data as SessionPayload;
    } finally {
      isLoading.value = false;
    }
  }

  async function join(displayName = 'Guest') {
    if (!sessionToken.value) {
      return null;
    }

    const { data } = await api.post(`/api/editor/sessions/${sessionToken.value}/join`, {
      display_name: displayName,
    });

    me.value = data.session_user ?? null;
    session.value = data.session ?? null;
    isJoined.value = true;
    await refresh();
    return me.value;
  }

  async function refresh() {
    if (!sessionToken.value) {
      return;
    }

    const { data } = await api.get(`/api/editor/sessions/${sessionToken.value}`);
    session.value = data;
    users.value = data.session_users ?? [];
  }

  async function destroy() {
    if (!sessionToken.value) {
      return;
    }

    await api.delete(`/api/editor/sessions/${sessionToken.value}`);
    reset();
  }

  function reset() {
    sessionToken.value = null;
    session.value = null;
    users.value = [];
    me.value = null;
    isJoined.value = false;
  }

  return {
    sessionToken,
    session,
    users,
    me,
    isLoading,
    isJoined,
    createForTemplate,
    load,
    join,
    refresh,
    destroy,
    reset,
  };
});
