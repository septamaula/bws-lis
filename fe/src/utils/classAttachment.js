import apiClient from '@/api/client'

export async function fetchClassAttachmentBlobUrl(filePath) {
  if (!filePath) return ''
  const response = await apiClient.get('/classes/attachment/download', {
    params: { path: filePath },
    responseType: 'blob'
  })
  return window.URL.createObjectURL(response.data)
}

export async function downloadClassAttachment(filePath, fileName) {
  if (!filePath) return
  const response = await apiClient.get('/classes/attachment/download', {
    params: {
      path: filePath,
      name: fileName || undefined
    },
    responseType: 'blob'
  })
  const url = window.URL.createObjectURL(response.data)
  const link = document.createElement('a')
  link.href = url
  link.download = fileName || String(filePath).split('/').pop() || 'attachment'
  document.body.appendChild(link)
  link.click()
  link.remove()
  window.URL.revokeObjectURL(url)
}
