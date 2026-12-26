import './style.css'

export { default as PdfViewer } from './PdfViewer.vue'
export { default as PdfComments } from './annotations/PdfComments.vue'
export type { CommentAddPayload } from './annotations/PdfComments.vue'
export type { PageRenderCallback, ViewerRedactionMask } from './PdfViewer.vue'
export {
  PdfApiError,
  createPdfClient,
  type ExportJobRecord,
  type ExportPdfPayload,
  type MergeLayerPayload,
  type PdfClient,
  type PdfClientOptions,
  type PdfDocumentMetadata,
  type PdfLayerRevisionRecord,
  type PdfLayersResponse,
  type PdfProblemPayload,
  type SaveLayerPayload,
} from './client'
