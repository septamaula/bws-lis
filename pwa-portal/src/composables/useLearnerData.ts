import { onMounted, onUnmounted, ref } from 'vue';
import apiClient from '@/api/client';
import type { LearnerPortalResponse } from '@/types/learner';

const portalData = ref<LearnerPortalResponse | null>(null);
const isLoading = ref<boolean>(false);
const isFetching = ref<boolean>(false);

export function resetLearnerPortalCache() {
  portalData.value = null;
}

export async function fetchLearnerPortal(showInitialLoader = false): Promise<LearnerPortalResponse | null> {
  if (showInitialLoader && !portalData.value) {
    isLoading.value = true;
  }
  isFetching.value = true;
  try {
    const { data } = await apiClient.get<LearnerPortalResponse>('/portal/learner');
    portalData.value = data;
    return data;
  } finally {
    isLoading.value = false;
    isFetching.value = false;
  }
}

export function useLearnerPortal(enabled = true) {
  const handleFocus = () => {
    if (enabled) {
      fetchLearnerPortal(false).catch(() => {});
    }
  };

  onMounted(() => {
    if (enabled) {
      fetchLearnerPortal(true).catch(() => {});
    }
    window.addEventListener('focus', handleFocus);
  });

  onUnmounted(() => {
    window.removeEventListener('focus', handleFocus);
  });

  return {
    data: portalData,
    isLoading,
    isFetching,
    refetch: () => fetchLearnerPortal(false),
  };
}

export function useSubmitTask() {
  const isPending = ref(false);

  const mutateAsync = async ({
    enrollmentId,
    notes,
    file,
  }: {
    enrollmentId: number;
    notes?: string;
    file?: File | null;
  }) => {
    isPending.value = true;
    try {
      const formData = new FormData();
      if (notes) {
        formData.append('notes', notes);
      }
      if (file) {
        formData.append('file', file);
      }
      const { data } = await apiClient.post(`/enrollments/${enrollmentId}/submit-task`, formData);
      await fetchLearnerPortal(false);
      return data;
    } finally {
      isPending.value = false;
    }
  };

  return { isPending, mutateAsync };
}

export function useSubmitLeaveConfirmation() {
  const isPending = ref(false);

  const mutateAsync = async ({
    enrollmentId,
    leave_status,
    leave_notes,
    attachment,
  }: {
    enrollmentId: number;
    leave_status: string;
    leave_notes?: string;
    attachment?: File | null;
  }) => {
    isPending.value = true;
    try {
      const formData = new FormData();
      formData.append('leave_status', leave_status);
      if (leave_notes) {
        formData.append('leave_notes', leave_notes);
      }
      if (attachment) {
        formData.append('attachment', attachment);
      }
      const { data } = await apiClient.post(`/portal/enrollments/${enrollmentId}/leave-confirmation`, formData);
      await fetchLearnerPortal(false);
      return data;
    } finally {
      isPending.value = false;
    }
  };

  return { isPending, mutateAsync };
}

export function useSubmitCourseEvaluation() {
  const isPending = ref(false);

  const mutateAsync = async ({
    enrollmentId,
    material_scores,
    instructor_scores,
    committee_scores,
    feedback_notes,
  }: {
    enrollmentId: number;
    material_scores: number[];
    instructor_scores: Array<{ slot: string; name: string; scores: number[] }>;
    committee_scores: number[];
    feedback_notes?: string;
  }) => {
    isPending.value = true;
    try {
      const { data } = await apiClient.post(`/portal/enrollments/${enrollmentId}/evaluation`, {
        material_scores,
        instructor_scores,
        committee_scores,
        feedback_notes,
      });
      await fetchLearnerPortal(false);
      return data;
    } finally {
      isPending.value = false;
    }
  };

  return { isPending, mutateAsync };
}

export function useSignCommitment() {
  const isPending = ref(false);

  const mutateAsync = async ({ enrollmentId }: { enrollmentId: number }) => {
    isPending.value = true;
    try {
      const { data } = await apiClient.post(`/portal/enrollments/${enrollmentId}/commitment`, {
        agreed: true,
      });
      await fetchLearnerPortal(false);
      return data;
    } finally {
      isPending.value = false;
    }
  };

  return { isPending, mutateAsync };
}
