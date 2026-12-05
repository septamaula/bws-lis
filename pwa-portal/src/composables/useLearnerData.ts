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

export function useJoinClass() {
  const isPending = ref(false);

  const mutateAsync = async ({ class_code }: { class_code: string }) => {
    isPending.value = true;
    try {
      const { data } = await apiClient.post('/portal/classes/join', { class_code });
      await fetchLearnerPortal(false);
      return data;
    } finally {
      isPending.value = false;
    }
  };

  return { isPending, mutateAsync };
}

export interface TransactionItemPayload {
  remarks: string;
  amount: number;
  file?: File | null;
  existing_file_url?: string | null;
  existing_file_name?: string | null;
}

function buildTransactionFormData(classCode: string, items: TransactionItemPayload[]): FormData {
  const formData = new FormData();
  formData.append('class_code', classCode);
  items.forEach((item, idx) => {
    formData.append(`items[${idx}][remarks]`, item.remarks);
    formData.append(`items[${idx}][amount]`, String(item.amount));
    if (item.file) {
      formData.append(`items[${idx}][file]`, item.file);
    }
    if (item.existing_file_url) {
      formData.append(`items[${idx}][existing_file_url]`, item.existing_file_url);
    }
    if (item.existing_file_name) {
      formData.append(`items[${idx}][existing_file_name]`, item.existing_file_name);
    }
  });
  return formData;
}

export function useCreateTransaction() {
  const isPending = ref(false);

  const mutateAsync = async ({
    class_code,
    items,
  }: {
    class_code: string;
    items: TransactionItemPayload[];
  }) => {
    isPending.value = true;
    try {
      const formData = buildTransactionFormData(class_code, items);
      const { data } = await apiClient.post('/portal/transactions', formData);
      await fetchLearnerPortal(false);
      return data;
    } finally {
      isPending.value = false;
    }
  };

  return { isPending, mutateAsync };
}

export function useUpdateTransaction() {
  const isPending = ref(false);

  const mutateAsync = async ({
    id,
    class_code,
    items,
  }: {
    id: number;
    class_code: string;
    items: TransactionItemPayload[];
  }) => {
    isPending.value = true;
    try {
      const formData = buildTransactionFormData(class_code, items);
      const { data } = await apiClient.post(`/portal/transactions/${id}/update`, formData);
      await fetchLearnerPortal(false);
      return data;
    } finally {
      isPending.value = false;
    }
  };

  return { isPending, mutateAsync };
}

export function useDeleteTransaction() {
  const isPending = ref(false);

  const mutateAsync = async ({ id }: { id: number }) => {
    isPending.value = true;
    try {
      const { data } = await apiClient.delete(`/portal/transactions/${id}`);
      await fetchLearnerPortal(false);
      return data;
    } finally {
      isPending.value = false;
    }
  };

  return { isPending, mutateAsync };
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
