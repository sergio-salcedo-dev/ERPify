/**
 * GENERATED from api/openapi.json by scripts/generate-api-contract.mjs. Do not edit.
 *
 * Regenerate with `make pwa.contract` after `make sf.openapi`; `make pwa.contract.dry-run`
 * (part of `pwa.quality`) fails when this file is stale.
 */

export interface ApiSchemas {
  AcceptInvitationRequest: {
    token: string;
    password?: string | null;
    currentPassword?: string | null;
    code?: string | null;
  };
  AccountUnlockResource: {
    id: string;
    email: string;
    unlocked: boolean;
  };
  AttachBankAccountEvidenceCommand: {
    documentId: string;
    kind: ApiSchemas["EvidenceKind"];
  };
  AuditEventDetailResource: {
    id: string;
    occurredOn: string;
    level: string;
    action: string;
    actorType: string;
    actorId: string | null;
    correlationId: string | null;
    resourceType: string | null;
    resourceId: string | null;
    actorErased: boolean;
    resourceErased: boolean;
    metadata: Record<string, unknown>;
  };
  AuditTimelineResource: {
    id: string;
    occurredOn: string;
    level: string;
    action: string;
    actorType: string;
    actorId: string | null;
    correlationId: string | null;
    resourceType: string | null;
    resourceId: string | null;
    actorErased: boolean;
    resourceErased: boolean;
  };
  BankAccountCollectionResource: {
    id: string;
    bankId: string;
    bankName: string;
    bankShortName: string;
    holderName: string;
    iban: string;
    bic: string | null;
    alias: string | null;
    currency: string;
    status: string;
  };
  BankAccountEvidenceResource: {
    id: string;
    documentId: string;
    kind: string;
    attachedAt: string;
    documentState: string | null;
    documentName: string | null;
    documentSizeBytes: number | null;
  };
  BankAccountListResource: {
    id: string;
    holderName: string;
    iban: string;
    bic: string | null;
    alias: string | null;
    currency: string;
    status: string;
  };
  BankAccountRealtimeTopicsResource: {
    collection: string;
    bankCollection: string;
    detail: string;
  };
  BankAccountResource: {
    id: string;
    bankId: string;
    holderName: string;
    iban: string;
    bic: string | null;
    alias: string | null;
    currency: string;
    status: string;
    createdAt: string;
    updatedAt: string;
  };
  BankAccountStatus: "ACTIVE" | "INACTIVE" | "CLOSED";
  BankCountResource: {
    total: number;
  };
  BankCreateResource: {
    id: string;
    name: string;
    shortName: string;
    createdAt: string;
    updatedAt: string;
  };
  BankDetailResource: {
    id: string;
    name: string;
    shortName: string;
    createdAt: string;
    updatedAt: string;
    accountCount: number;
    logoImageId: string | null;
  };
  BankListResource: {
    id: string;
    name: string;
    shortName: string;
    createdAt: string;
    updatedAt: string;
    accountCount: number;
    logoImageId: string | null;
  };
  BankRealtimeTopicsResource: {
    collection: string;
    detail: string;
  };
  BankUpdateResource: {
    id: string;
    name: string;
    shortName: string;
    createdAt: string;
    updatedAt: string;
  };
  ChangeBankAccountStatusCommand: {
    status: ApiSchemas["BankAccountStatus"];
  };
  ChangeMyPasswordRequest: {
    currentPassword: string;
    newPassword: string;
    code?: string | null;
  };
  ChangeUserRolesRequest: {
    roles: string[];
    currentPassword: string;
    code?: string | null;
  };
  ChangeUserStatusRequest: {
    status: "ACTIVE" | "SUSPENDED" | "DEACTIVATED";
    currentPassword: string;
    code?: string | null;
  };
  ConfirmTotpFactorRequest: {
    code: string;
  };
  CreateBankAccountCommand: {
    bankId: string;
    holderName: string;
    iban: string;
    bic?: string | null;
    alias?: string | null;
    currency?: ApiSchemas["Currency"];
  };
  CreateBankCommand: {
    name: string;
    shortName: string;
  };
  CsvSeparator: "comma" | "semicolon";
  Currency: "EUR";
  DeclareUploadCommand: {
    size: number;
    sha256?: string | null;
    idempotencyKey?: string | null;
    retentionReason: ApiSchemas["RetentionReason"];
    legalBasis: ApiSchemas["LegalBasis"];
    reviewAt?: string | null;
  };
  DisableTotpFactorRequest: {
    currentPassword: string;
    code?: string | null;
  };
  DocumentCustodyPageResource: {
    entries: ({
      actorId: string | null;
      event: string;
      occurredAt: string;
      reason: string | null;
      seq: number;
    })[];
    nextAfterSeq: number | null;
  };
  DocumentCustodyResource: {
    id: string;
    seriesId: string;
    predecessorId: string | null;
    state: string;
    digest: string;
    sizeBytes: number;
    name: string | null;
    retentionReason: string | null;
    legalBasis: string | null;
    reviewAt: string | null;
    createdAt: string;
    entries: ({
      actorId: string | null;
      event: string;
      occurredAt: string;
      reason: string | null;
      seq: number;
    })[];
    nextAfterSeq: number | null;
  };
  DocumentListResource: {
    id: string;
    seriesId: string;
    predecessorId: string | null;
    state: string;
    digest: string;
    sizeBytes: number;
    name: string | null;
    retentionReason: string | null;
    legalBasis: string | null;
    reviewAt: string | null;
    createdAt: string;
  };
  DocumentReceiptResource: {
    id: string;
    state: string;
    digest: string;
    sizeBytes: number;
  };
  DocumentSeriesResource: {
    seriesId: string;
    versions: ApiSchemas["DocumentVersionResource"][];
    nextAfterId: string | null;
  };
  DocumentVersionResource: {
    id: string;
    predecessorId: string | null;
    state: string;
    digest: string;
    sizeBytes: number;
    retentionReason: string | null;
    legalBasis: string | null;
    reviewAt: string | null;
    uploaderId: string | null;
    createdAt: string;
  };
  EnrolTotpFactorRequest: {
    currentPassword: string;
    code?: string | null;
  };
  EraseDocumentRequest: {
    reason: ApiSchemas["ErasureReason"];
    currentPassword: string;
    code?: string | null;
  };
  EraseIdentityRequest: {
    currentPassword: string;
    code?: string | null;
  };
  ErasureReason: "data_subject_request" | "legal_obligation" | "uploaded_in_error" | "retention_expired";
  EvidenceKind: "ownership-certificate";
  FilterOperator: "eq" | "in" | "contains" | "gt" | "gte" | "lt" | "lte";
  FilterQuery: {
    field: string;
    operator: ApiSchemas["FilterOperator"];
    value?: unknown[] | Record<string, unknown> | string;
    [key: string]: unknown;
  };
  ForgotPasswordRequest: {
    email: string;
  };
  GenerateRecoveryCodesRequest: {
    currentPassword: string;
    code?: string | null;
  };
  HealthResource: {
    status: string;
    service: string;
    datetime: string;
  };
  HeldImageResource: {
    imageId: string;
  };
  InviteUserRequest: {
    email: string;
    roles: string[];
    currentPassword?: string;
    code?: string | null;
  };
  LegalBasis: "consent" | "contract" | "legal-obligation" | "vital-interests" | "public-task" | "legitimate-interests";
  LookupBankAccountByIbanQuery: {
    iban: string;
  };
  MeResource: {
    id: string;
    email: string;
    roles: string[];
    permissions: string[];
    hasAvatar: boolean;
    secondFactorEnabled: boolean;
    memberships: ApiSchemas["MembershipResource"][];
    chooseOrganization: boolean;
    sessionTag: string;
  };
  MembershipResource: {
    id: string;
    organizationName: string;
    active: boolean;
  };
  MintRecoverySecretRequest: {
    currentPassword: string;
    code?: string | null;
  };
  MintedRecoverySecretResource: {
    secret: string;
    mintedAt: string;
    expiresAt: string;
  };
  OrganizationMemberResource: {
    userId: string;
    email: string;
    status: string;
    roles: string[];
    joinedAt: string;
  };
  OrganizationResource: {
    id: string;
    name: string;
    createdAt: string;
    updatedAt: string;
  };
  Pagination: {
    hasNext: boolean;
    hasPrev: boolean;
    count: number | null;
    links: {
      next: string | null;
      prev: string | null;
    };
  };
  PaginationMode: "detailed" | "light";
  PersonStatus: "INVITED" | "ACTIVE" | "SUSPENDED" | "DEACTIVATED" | "REVOKED";
  ProblemDetails: {
    type: string;
    title: string;
    status: number;
    detail?: string;
    instance: string;
    "correlation-id": string;
    violations?: ApiSchemas["ProblemViolation"][];
    [key: string]: unknown;
  };
  ProblemViolation: {
    field: string;
    message: string;
    code: string;
  };
  RecoveryCodesResource: {
    recoveryCodes: string[];
  };
  RecoverySecretResource: {
    exists: boolean;
    live: boolean;
    mintedAt: string | null;
    expiresAt: string | null;
  };
  RedeemRecoverySecretRequest: {
    secret: string;
    code?: string | null;
  };
  RemoveFromOrganizationRequest: {
    currentPassword: string;
    code?: string | null;
  };
  RescanDocumentRequest: {
    reason: ApiSchemas["RescanReason"];
  };
  RescanReason: "scanner_outage_resolved" | "scanner_limits_changed" | "failure_investigated";
  ResetPasswordRequest: {
    token: string;
    password: string;
    code?: string | null;
  };
  ResetSecondFactorRequest: {
    currentPassword: string;
    code?: string | null;
    confirmLockedFactor?: boolean;
  };
  RetentionReason: "contract-execution" | "tax-and-accounting" | "technical-file" | "legal-claims";
  RevokeRecoverySecretRequest: {
    currentPassword: string;
    code?: string | null;
  };
  SeriesErasureResource: {
    seriesId: string;
    erased: string[];
    remaining: string[];
  };
  SessionNotOpenedResource: {
    reason: string;
  };
  SessionResource: {
    id: string;
    device: string;
    createdAt: string;
    current: boolean;
  };
  SortDirection: "ASC" | "DESC";
  SwitchOrganizationRequest: {
    membershipId: string;
  };
  TotpEnrolmentResource: {
    secret: string;
    provisioningUri: string;
  };
  TotpFactorEnabledResource: {
    enabledAt: string;
    recoveryCodes: string[];
    reason: string | null;
  };
  UpdateBankAccountCommand: {
    holderName: string;
    iban: string;
    bic?: string | null;
    alias?: string | null;
    currency?: ApiSchemas["Currency"];
  };
  UpdateBankCommand: {
    name: string;
    shortName: string;
  };
  UpdateMyPreferencesRequest: {
    theme?: string;
    language?: string;
  };
  UploadResource: {
    id: string | null;
    state: string;
    documentId: string | null;
    expiresAt: string | null;
  };
  UserDetailResource: {
    id: string;
    email: string;
    status: string;
    roles: string[];
    createdAt: string;
    updatedAt: string;
    hasAvatar: boolean;
    secondFactorEnabled: boolean;
    secondFactorLocked: boolean;
  };
  UserListResource: {
    id: string;
    email: string;
    status: string;
    roles: string[];
    createdAt: string;
    updatedAt: string;
    hasAvatar: boolean;
  };
  UserPreferencesResource: {
    theme: string | null;
    language: string | null;
  };
}

export interface ApiOperations {
  backoffice_audit_event_detail: {
    pathParams: {
      id: string;
    };
    query: never;
    requestBody: never;
    responses: {
      200: {
        data: ApiSchemas["AuditEventDetailResource"];
      };
    };
  };
  backoffice_audit_timeline_export: {
    pathParams: never;
    query: {
      after?: string;
      before?: string;
      limit?: number;
      paginationMode?: ApiSchemas["PaginationMode"];
      filters?: ApiSchemas["FilterQuery"][];
      sort?: string;
      direction?: ApiSchemas["SortDirection"];
      separator?: ApiSchemas["CsvSeparator"];
    };
    requestBody: never;
    responses: unknown;
  };
  backoffice_audit_timeline_search: {
    pathParams: never;
    query: {
      after?: string;
      before?: string;
      limit?: number;
      paginationMode?: ApiSchemas["PaginationMode"];
      filters?: ApiSchemas["FilterQuery"][];
      sort?: string;
      direction?: ApiSchemas["SortDirection"];
    };
    requestBody: never;
    responses: {
      200: {
        data: ApiSchemas["AuditTimelineResource"][];
        pagination: ApiSchemas["Pagination"];
      };
    };
  };
  backoffice_bank_account_change_status: {
    pathParams: {
      id: string;
    };
    query: never;
    requestBody: ApiSchemas["ChangeBankAccountStatusCommand"];
    responses: {
      200: {
        data: ApiSchemas["BankAccountResource"];
      };
    };
  };
  backoffice_bank_account_collection_search: {
    pathParams: never;
    query: {
      after?: string;
      before?: string;
      limit?: number;
      paginationMode?: ApiSchemas["PaginationMode"];
      filters?: ApiSchemas["FilterQuery"][];
      sort?: string;
      direction?: ApiSchemas["SortDirection"];
    };
    requestBody: never;
    responses: {
      200: {
        data: ApiSchemas["BankAccountCollectionResource"][];
        pagination: ApiSchemas["Pagination"];
      };
    };
  };
  backoffice_bank_account_create: {
    pathParams: never;
    query: never;
    requestBody: ApiSchemas["CreateBankAccountCommand"];
    responses: {
      201: {
        data: ApiSchemas["BankAccountResource"];
      };
    };
  };
  backoffice_bank_account_delete: {
    pathParams: {
      id: string;
    };
    query: never;
    requestBody: never;
    responses: {
      204: undefined;
    };
  };
  backoffice_bank_account_evidence_attach: {
    pathParams: {
      id: string;
    };
    query: never;
    requestBody: ApiSchemas["AttachBankAccountEvidenceCommand"];
    responses: {
      201: {
        data: ApiSchemas["BankAccountEvidenceResource"];
      };
    };
  };
  backoffice_bank_account_evidence_list: {
    pathParams: {
      id: string;
    };
    query: never;
    requestBody: never;
    responses: {
      200: {
        data: ApiSchemas["BankAccountEvidenceResource"][];
      };
    };
  };
  backoffice_bank_account_get: {
    pathParams: {
      id: string;
    };
    query: never;
    requestBody: never;
    responses: {
      200: {
        data: ApiSchemas["BankAccountResource"];
      };
    };
  };
  backoffice_bank_account_iban_lookup: {
    pathParams: never;
    query: never;
    requestBody: ApiSchemas["LookupBankAccountByIbanQuery"];
    responses: {
      200: {
        data: ApiSchemas["BankAccountCollectionResource"];
      };
    };
  };
  backoffice_bank_account_realtime_authorize: {
    pathParams: never;
    query: never;
    requestBody: never;
    responses: {
      200: {
        data: ApiSchemas["BankAccountRealtimeTopicsResource"];
      };
    };
  };
  backoffice_bank_account_search: {
    pathParams: {
      id: string;
    };
    query: {
      after?: string;
      before?: string;
      limit?: number;
      paginationMode?: ApiSchemas["PaginationMode"];
      filters?: ApiSchemas["FilterQuery"][];
      sort?: string;
      direction?: ApiSchemas["SortDirection"];
    };
    requestBody: never;
    responses: {
      200: {
        data: ApiSchemas["BankAccountListResource"][];
        pagination: ApiSchemas["Pagination"];
      };
    };
  };
  backoffice_bank_account_update: {
    pathParams: {
      id: string;
    };
    query: never;
    requestBody: ApiSchemas["UpdateBankAccountCommand"];
    responses: {
      200: {
        data: ApiSchemas["BankAccountResource"];
      };
    };
  };
  backoffice_bank_count: {
    pathParams: never;
    query: never;
    requestBody: never;
    responses: {
      200: ApiSchemas["BankCountResource"];
    };
  };
  backoffice_bank_create: {
    pathParams: never;
    query: never;
    requestBody: ApiSchemas["CreateBankCommand"];
    responses: {
      201: {
        data: ApiSchemas["BankCreateResource"];
      };
    };
  };
  backoffice_bank_delete: {
    pathParams: {
      id: string;
    };
    query: never;
    requestBody: never;
    responses: {
      204: undefined;
    };
  };
  backoffice_bank_get: {
    pathParams: {
      id: string;
    };
    query: never;
    requestBody: never;
    responses: {
      200: {
        data: ApiSchemas["BankDetailResource"];
      };
    };
  };
  backoffice_bank_logo_remove: {
    pathParams: {
      id: string;
    };
    query: never;
    requestBody: never;
    responses: {
      204: undefined;
    };
  };
  backoffice_bank_logo_set: {
    pathParams: {
      id: string;
    };
    query: never;
    requestBody: unknown;
    responses: {
      200: ApiSchemas["HeldImageResource"];
    };
  };
  backoffice_bank_realtime_authorize: {
    pathParams: never;
    query: never;
    requestBody: never;
    responses: {
      200: {
        data: ApiSchemas["BankRealtimeTopicsResource"];
      };
    };
  };
  backoffice_bank_search: {
    pathParams: never;
    query: {
      after?: string;
      before?: string;
      limit?: number;
      paginationMode?: ApiSchemas["PaginationMode"];
      filters?: ApiSchemas["FilterQuery"][];
      sort?: string;
      direction?: ApiSchemas["SortDirection"];
    };
    requestBody: never;
    responses: {
      200: {
        data: ApiSchemas["BankListResource"][];
        pagination: ApiSchemas["Pagination"];
      };
    };
  };
  backoffice_bank_update: {
    pathParams: {
      id: string;
    };
    query: never;
    requestBody: ApiSchemas["UpdateBankCommand"];
    responses: {
      200: {
        data: ApiSchemas["BankUpdateResource"];
      };
    };
  };
  backoffice_health: {
    pathParams: never;
    query: never;
    requestBody: never;
    responses: {
      200: {
        data: ApiSchemas["HealthResource"];
      };
    };
  };
  backoffice_health_database: {
    pathParams: never;
    query: never;
    requestBody: never;
    responses: {
      200: {
        data: ApiSchemas["HealthResource"];
      };
    };
  };
  backoffice_invitation_create: {
    pathParams: never;
    query: never;
    requestBody: ApiSchemas["InviteUserRequest"];
    responses: {
      201: undefined;
    };
  };
  backoffice_user_avatar_get: {
    pathParams: {
      id: string;
    };
    query: never;
    requestBody: never;
    responses: unknown;
  };
  backoffice_user_avatar_remove: {
    pathParams: {
      id: string;
    };
    query: never;
    requestBody: never;
    responses: {
      204: undefined;
    };
  };
  backoffice_user_avatar_set: {
    pathParams: {
      id: string;
    };
    query: never;
    requestBody: unknown;
    responses: {
      200: ApiSchemas["HeldImageResource"];
    };
  };
  backoffice_user_change_roles: {
    pathParams: {
      id: string;
    };
    query: never;
    requestBody: ApiSchemas["ChangeUserRolesRequest"];
    responses: {
      200: {
        data: ApiSchemas["UserDetailResource"];
      };
    };
  };
  backoffice_user_change_status: {
    pathParams: {
      id: string;
    };
    query: never;
    requestBody: ApiSchemas["ChangeUserStatusRequest"];
    responses: {
      200: {
        data: ApiSchemas["UserDetailResource"];
      };
    };
  };
  backoffice_user_erase: {
    pathParams: {
      id: string;
    };
    query: never;
    requestBody: ApiSchemas["EraseIdentityRequest"];
    responses: {
      204: undefined;
    };
  };
  backoffice_user_get: {
    pathParams: {
      id: string;
    };
    query: never;
    requestBody: never;
    responses: {
      200: {
        data: ApiSchemas["UserDetailResource"];
      };
    };
  };
  backoffice_user_invitation_resend: {
    pathParams: {
      userId: string;
    };
    query: never;
    requestBody: unknown;
    responses: {
      204: undefined;
    };
  };
  backoffice_user_invitation_revoke: {
    pathParams: {
      userId: string;
    };
    query: never;
    requestBody: never;
    responses: {
      204: undefined;
    };
  };
  backoffice_user_remove: {
    pathParams: {
      id: string;
    };
    query: never;
    requestBody: ApiSchemas["RemoveFromOrganizationRequest"];
    responses: {
      204: undefined;
    };
  };
  backoffice_user_reset_second_factor: {
    pathParams: {
      id: string;
    };
    query: never;
    requestBody: ApiSchemas["ResetSecondFactorRequest"];
    responses: {
      204: undefined;
    };
  };
  backoffice_user_search: {
    pathParams: never;
    query: {
      after?: string;
      before?: string;
      limit?: number;
      paginationMode?: ApiSchemas["PaginationMode"];
      filters?: ApiSchemas["FilterQuery"][];
      sort?: string;
      direction?: ApiSchemas["SortDirection"];
    };
    requestBody: never;
    responses: {
      200: {
        data: ApiSchemas["UserListResource"][];
        pagination: ApiSchemas["Pagination"];
      };
    };
  };
  backoffice_user_unlock: {
    pathParams: {
      id: string;
    };
    query: never;
    requestBody: unknown;
    responses: {
      200: {
        data: ApiSchemas["AccountUnlockResource"];
      };
    };
  };
  documents_custody: {
    pathParams: {
      id: string;
    };
    query: {
      afterSeq?: number;
      limit?: number;
    };
    requestBody: never;
    responses: {
      200: {
        data: ApiSchemas["DocumentCustodyPageResource"] | ApiSchemas["DocumentCustodyResource"];
      };
    };
  };
  documents_erase: {
    pathParams: {
      id: string;
    };
    query: never;
    requestBody: ApiSchemas["EraseDocumentRequest"];
    responses: {
      200: {
        data: ApiSchemas["DocumentReceiptResource"];
      };
    };
  };
  documents_list: {
    pathParams: never;
    query: {
      after?: string;
      before?: string;
      limit?: number;
      paginationMode?: ApiSchemas["PaginationMode"];
      filters?: ApiSchemas["FilterQuery"][];
      sort?: string;
      direction?: ApiSchemas["SortDirection"];
    };
    requestBody: never;
    responses: {
      200: {
        data: ApiSchemas["DocumentListResource"][];
        pagination: ApiSchemas["Pagination"];
      };
    };
  };
  documents_preview: {
    pathParams: {
      id: string;
      page: string;
    };
    query: never;
    requestBody: never;
    responses: unknown;
  };
  documents_read: {
    pathParams: {
      id: string;
    };
    query: never;
    requestBody: never;
    responses: unknown;
  };
  documents_rescan: {
    pathParams: {
      id: string;
    };
    query: never;
    requestBody: ApiSchemas["RescanDocumentRequest"];
    responses: {
      200: {
        data: ApiSchemas["DocumentReceiptResource"];
      };
    };
  };
  documents_series: {
    pathParams: {
      seriesId: string;
    };
    query: {
      afterId?: string;
      limit?: number;
    };
    requestBody: never;
    responses: {
      200: {
        data: ApiSchemas["DocumentSeriesResource"];
      };
    };
  };
  documents_series_erase: {
    pathParams: {
      seriesId: string;
    };
    query: never;
    requestBody: ApiSchemas["EraseDocumentRequest"];
    responses: {
      200: {
        data: ApiSchemas["SeriesErasureResource"];
      };
    };
  };
  documents_upload_content: {
    pathParams: {
      id: string;
    };
    query: never;
    requestBody: unknown;
    responses: {
      200: {
        data: ApiSchemas["DocumentReceiptResource"];
      };
      201: {
        data: ApiSchemas["DocumentReceiptResource"];
      };
    };
  };
  documents_upload_declare: {
    pathParams: never;
    query: never;
    requestBody: ApiSchemas["DeclareUploadCommand"];
    responses: {
      200: {
        data: ApiSchemas["UploadResource"];
      };
      201: {
        data: ApiSchemas["UploadResource"];
      };
    };
  };
  documents_version_declare: {
    pathParams: {
      id: string;
    };
    query: never;
    requestBody: ApiSchemas["DeclareUploadCommand"];
    responses: {
      200: {
        data: ApiSchemas["UploadResource"];
      };
      201: {
        data: ApiSchemas["UploadResource"];
      };
    };
  };
  frontoffice_health: {
    pathParams: never;
    query: never;
    requestBody: never;
    responses: {
      200: {
        data: ApiSchemas["HealthResource"];
      };
    };
  };
  iam_invitation_accept: {
    pathParams: never;
    query: never;
    requestBody: ApiSchemas["AcceptInvitationRequest"];
    responses: {
      200: {
        data: ApiSchemas["SessionNotOpenedResource"];
      };
      204: undefined;
    };
  };
  iam_me: {
    pathParams: never;
    query: never;
    requestBody: never;
    responses: {
      200: {
        data: ApiSchemas["MeResource"];
      };
    };
  };
  iam_me_change_password: {
    pathParams: never;
    query: never;
    requestBody: ApiSchemas["ChangeMyPasswordRequest"];
    responses: {
      200: {
        data: ApiSchemas["SessionNotOpenedResource"];
      };
      204: undefined;
    };
  };
  iam_me_confirm_totp: {
    pathParams: never;
    query: never;
    requestBody: ApiSchemas["ConfirmTotpFactorRequest"];
    responses: {
      200: {
        data: ApiSchemas["TotpFactorEnabledResource"];
      };
    };
  };
  iam_me_disable_totp: {
    pathParams: never;
    query: never;
    requestBody: ApiSchemas["DisableTotpFactorRequest"];
    responses: {
      204: undefined;
    };
  };
  iam_me_enrol_totp: {
    pathParams: never;
    query: never;
    requestBody: ApiSchemas["EnrolTotpFactorRequest"];
    responses: {
      201: {
        data: ApiSchemas["TotpEnrolmentResource"];
      };
    };
  };
  iam_me_generate_recovery_codes: {
    pathParams: never;
    query: never;
    requestBody: ApiSchemas["GenerateRecoveryCodesRequest"];
    responses: {
      201: {
        data: ApiSchemas["RecoveryCodesResource"];
      };
    };
  };
  iam_me_get_recovery_secret: {
    pathParams: never;
    query: never;
    requestBody: never;
    responses: {
      200: {
        data: ApiSchemas["RecoverySecretResource"];
      };
    };
  };
  iam_me_mint_recovery_secret: {
    pathParams: never;
    query: never;
    requestBody: ApiSchemas["MintRecoverySecretRequest"];
    responses: {
      201: {
        data: ApiSchemas["MintedRecoverySecretResource"];
      };
    };
  };
  iam_me_preferences: {
    pathParams: never;
    query: never;
    requestBody: never;
    responses: {
      200: {
        data: ApiSchemas["UserPreferencesResource"];
      };
    };
  };
  iam_me_revoke_recovery_secret: {
    pathParams: never;
    query: never;
    requestBody: ApiSchemas["RevokeRecoverySecretRequest"];
    responses: {
      204: undefined;
    };
  };
  iam_me_update_preferences: {
    pathParams: never;
    query: never;
    requestBody: ApiSchemas["UpdateMyPreferencesRequest"];
    responses: {
      200: {
        data: ApiSchemas["UserPreferencesResource"];
      };
    };
  };
  iam_my_sessions: {
    pathParams: never;
    query: never;
    requestBody: never;
    responses: {
      200: {
        data: ApiSchemas["SessionResource"][];
      };
    };
  };
  iam_revoke_current_session: {
    pathParams: never;
    query: never;
    requestBody: unknown;
    responses: {
      204: undefined;
    };
  };
  iam_revoke_other_sessions: {
    pathParams: never;
    query: never;
    requestBody: unknown;
    responses: {
      204: undefined;
    };
  };
  iam_switch_organization: {
    pathParams: never;
    query: never;
    requestBody: ApiSchemas["SwitchOrganizationRequest"];
    responses: {
      204: undefined;
    };
  };
  identity_forgot_password: {
    pathParams: never;
    query: never;
    requestBody: ApiSchemas["ForgotPasswordRequest"];
    responses: {
      202: undefined;
    };
  };
  identity_login: {
    pathParams: never;
    query: never;
    requestBody: unknown;
    responses: {
      204: undefined;
    };
  };
  identity_redeem_recovery_secret: {
    pathParams: never;
    query: never;
    requestBody: ApiSchemas["RedeemRecoverySecretRequest"];
    responses: {
      204: undefined;
    };
  };
  identity_reset_password: {
    pathParams: never;
    query: never;
    requestBody: ApiSchemas["ResetPasswordRequest"];
    responses: {
      200: {
        data: ApiSchemas["SessionNotOpenedResource"];
      };
      204: undefined;
    };
  };
  organization_get: {
    pathParams: never;
    query: never;
    requestBody: never;
    responses: {
      200: {
        data: ApiSchemas["OrganizationResource"];
      };
    };
  };
  organization_member_search: {
    pathParams: never;
    query: {
      after?: string;
      before?: string;
      limit?: number;
      paginationMode?: ApiSchemas["PaginationMode"];
      filters?: ApiSchemas["FilterQuery"][];
      sort?: string;
      direction?: ApiSchemas["SortDirection"];
    };
    requestBody: never;
    responses: {
      200: {
        data: ApiSchemas["OrganizationMemberResource"][];
        pagination: ApiSchemas["Pagination"];
      };
    };
  };
  shared_image_get: {
    pathParams: {
      imageId: string;
    };
    query: never;
    requestBody: never;
    responses: unknown;
  };
}

export type ApiOperationId = keyof ApiOperations;

/** The JSON body an operation is sent; `never` when it takes none, `unknown` when the API does not type it. */
export type ApiRequestBody<Id extends ApiOperationId> = ApiOperations[Id]["requestBody"];

/** The JSON body an operation answers one status with. Not indexable for an operation the API does not type. */
export type ApiResponseBody<
  Id extends ApiOperationId,
  Status extends keyof ApiOperations[Id]["responses"],
> = ApiOperations[Id]["responses"][Status];
