import { inject, injectable } from "inversify";
import type { HttpClient } from "@/context/shared/http-client/domain/HttpClient";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";
import type { DocumentEraser, ErasureReason } from "../domain/DocumentEraser";

/**
 * HTTP adapter over `POST /documents/{id}/erase`. The reason and the password travel in the JSON
 * body, never the query. The answer (the document, now `erased`) is not read: the caller reloads
 * whatever lists it. No status is interpreted here.
 */
@injectable()
export class ApiDocumentEraser implements DocumentEraser {
  constructor(@inject("HttpClient") private readonly httpClient: HttpClient) {}

  async erase(documentId: string, reason: ErasureReason, currentPassword: string): Promise<void> {
    await this.httpClient.post<{ reason: ErasureReason; currentPassword: string }, unknown>(
      API_ENDPOINTS.DOCUMENTS.ERASE(documentId),
      { reason, currentPassword },
    );
  }
}
