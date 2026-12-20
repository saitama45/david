import { formatBytes } from '@/lib/imageCompression'

/**
 * Why a save would be refused by the server before the app sees it, or null when it fits.
 *
 * The web server answers a request that is too large with its own "413 Request Entity Too
 * Large" page, and PHP drops the files beyond its count without a word, so a form that sends
 * many photos in one save checks them here first. `limits` is the page's `uploadLimits` prop
 * (App\Support\UploadLimits): { max_files, max_file_bytes, max_request_bytes }.
 */
export const uploadProblem = (files, limits) => {
  if (!limits || !files || files.length === 0) return null

  const tooLarge = limits.max_file_bytes
    ? files.find((file) => file.size > limits.max_file_bytes)
    : null

  if (tooLarge) {
    return `The photo ${tooLarge.name} is ${formatBytes(tooLarge.size)}. One photo may be up to ${formatBytes(limits.max_file_bytes)}. Remove it and attach a smaller one.`
  }

  if (limits.max_files && files.length > limits.max_files) {
    return `This record carries ${files.length} photos. One save takes up to ${limits.max_files}. Remove some photos, or save the items as two records.`
  }

  const total = files.reduce((sum, file) => sum + file.size, 0)

  if (limits.max_request_bytes && total > limits.max_request_bytes) {
    return `The photos of this record add up to ${formatBytes(total)}. One save takes up to ${formatBytes(limits.max_request_bytes)}. Remove some photos, or save the items as two records.`
  }

  return null
}
