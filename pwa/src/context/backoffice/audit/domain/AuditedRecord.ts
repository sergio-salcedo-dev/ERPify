/** One audited record, named the way `audit_log` names it: its resource type and its id. */
export interface AuditedRecord {
  resourceType: string;
  resourceId: string;
}

/**
 * The resource types the back-office shows a history for, spelled as the API files their rows
 * (`AuditedEntity::auditResource()`). A history asked under any other spelling matches nothing.
 */
export const AuditResourceType = {
  Bank: "Bank",
  BankAccount: "BankAccount",
} as const;
export type AuditResourceType = (typeof AuditResourceType)[keyof typeof AuditResourceType];
