export {
  convertDocxToPdf,
  sha256Hex,
  verifyProfileQualification,
} from './convert.ts';

export type {
  ConvertRequest,
  ConvertResult,
  FontDigest,
  IndependentPdfRead,
  PageDiagnostic,
  QualificationManifest,
  QualificationProfile,
} from './convert.ts';

export {
  buildPagePlan,
  extractPages,
  mergePages,
  rotatePages,
  transferAllowedAnnotations,
  validateMaskCoordinates,
} from './pagePlan.ts';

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
} from './pagePlan.ts';

export {
  INCREMENTAL_SAVE_FORBIDDEN,
  REDACTION_SCOPE_WARNING,
  assertRedactionConfirmation,
  auditRedactionPreconditions,
  redactCopy,
} from './redactCopy.ts';

export type {
  RedactCopyRequest,
  RedactCopyResult,
  RedactedContainerPayload,
  RedactionConfirmation,
  RenderedPageSurface,
  ReusedObjectRisk,
} from './redactCopy.ts';

export { verifyCopy } from './verifyCopy.ts';

export type {
  VerifyCopyIssue,
  VerifyCopyOptions,
  VerifyCopyResult,
} from './verifyCopy.ts';
