import { onMounted, onUnmounted, ref } from 'vue';
import apiClient from '@/api/client';

const portalData = ref(null);
const activeYearFilter = ref(null);
const isLoading = ref(false);
const isFetching = ref(false);
const photoBlobCache = new Map();

export function resetLearnerPortalCache() {
  portalData.value = null;
  activeYearFilter.value = null;
  photoBlobCache.forEach((blobUrl) => {
    try {
      window.URL.revokeObjectURL(blobUrl);
    } catch {
      // Ignore revoke errors during teardown.
    }
  });
  photoBlobCache.clear();
}

export async function fetchPortalPhotoBlobUrl(streamUrl) {
  if (!streamUrl) return '';
  if (photoBlobCache.has(streamUrl)) {
    return photoBlobCache.get(streamUrl);
  }
  const response = await apiClient.get(streamUrl, {
    responseType: 'blob',
  });
  const blobUrl = window.URL.createObjectURL(response.data);
  photoBlobCache.set(streamUrl, blobUrl);
  return blobUrl;
}

export async function fetchLearnerPortal(showInitialLoader = false, year = undefined) {
  if (year !== undefined) {
    activeYearFilter.value = year;
  }
  if (showInitialLoader && !portalData.value) {
    isLoading.value = true;
  }
  isFetching.value = true;
  try {
    const params = activeYearFilter.value !== null && activeYearFilter.value !== undefined
      ? { year: activeYearFilter.value }
      : undefined;
    const { data } = await apiClient.get('/portal/learner', { params });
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
      fetchLearnerPortal(false).catch(() => { });
    }
  };

  onMounted(() => {
    if (enabled) {
      fetchLearnerPortal(true).catch(() => { });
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
    selectedYear: activeYearFilter,
    refetch: (year = undefined) => fetchLearnerPortal(false, year),
  };
}

export function useJoinClass() {
  const isPending = ref(false);

  const mutateAsync = async ({ class_code }) => {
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

function buildTransactionFormData(classCode, items) {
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

  const mutateAsync = async ({ class_code, items }) => {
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

  const mutateAsync = async ({ id, class_code, items }) => {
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

  const mutateAsync = async ({ id }) => {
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

  const mutateAsync = async ({ enrollmentId, notes, file }) => {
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

  const mutateAsync = async ({ enrollmentId, leave_status, leave_notes, attachment }) => {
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

  const mutateAsync = async ({ enrollmentId }) => {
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
