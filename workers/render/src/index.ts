export {
  convertDocxToPdf,
  sha256Hex,
  verifyProfileQualification,
} from './convert.js'

export type {
  ConvertRequest,
  ConvertResult,
  FontDigest,
  IndependentPdfRead,
  PageDiagnostic,
  QualificationManifest,
  QualificationProfile,
} from './convert.js'

export {
  buildPagePlan,
  extractPages,
  mergePages,
  rotatePages,
  transferAllowedAnnotations,
  validateMaskCoordinates,
} from './pagePlan.js'

export type {
  AnnotationRect,
  PageOperation,
  PagePermission,
  PagePlan,
  PagePlanOptions,
  PageSelection,
  PlannedPage,
  RedactionMaskRect,
  RotationDegrees,
  SourceDocumentRef,
  SourcePageSpec,
  SourceToOutputEntry,
  TransferredAnnotation,
} from './pagePlan.js'

export { executePagePlan } from './pageOps.js'
export type { ExecutePagePlanResult } from './pageOps.js'

export {
  INCREMENTAL_SAVE_FORBIDDEN,
  REDACTION_SCOPE_WARNING,
  assertRedactionConfirmation,
  auditRedactionPreconditions,
  redactCopy,
} from './redactCopy.js'

export type {
  RedactCopyRequest,
  RedactCopyResult,
  RedactionConfirmation,
  RenderedPageSurface,
  ReusedObjectRisk,
} from './redactCopy.js'

export { verifyCopy } from './verifyCopy.js'

export type {
  VerifyCopyIssue,
  VerifyCopyOptions,
  VerifyCopyResult,
} from './verifyCopy.js'
