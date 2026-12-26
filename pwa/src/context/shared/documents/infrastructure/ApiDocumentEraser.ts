import { inject, injectable } from "inversify";
import type { PasswordProof } from "@/context/shared/access/domain/PasswordProof";
import { passwordProofBody } from "@/context/shared/access/infrastructure/passwordProofBody";
import {
  MALFORMED_RESPONSE_ENVELOPE,
  type HttpClient,
} from "@/context/shared/http-client/domain/HttpClient";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";
import type { ApiRequestBody } from "@/context/shared/http-client/infrastructure/apiContract.generated";
import type { DocumentEraser, ErasureReason } from "../domain/DocumentEraser";

/** A 2xx whose body the transport could not parse: the erasure committed, only its answer is unreadable. */
function isUnreadableSuccess(error: unknown): boolean {
  return (
    error instanceof HttpError &&
    error.problem.type === MALFORMED_RESPONSE_ENVELOPE &&
    error.problem.status >= 200 &&
    error.problem.status < 300
  );
}

/**
 * HTTP adapter over `POST /documents/{id}/erase`. The reason and the password travel in the JSON
 * body, never the query. The answer (the document, now `erased`) is not read — the caller reloads
 * whatever lists it — so a success whose body cannot be parsed is still a success. No other status
 * is interpreted here.
 */
@injectable()
export class ApiDocumentEraser implements DocumentEraser {
  constructor(@inject("HttpClient") private readonly httpClient: HttpClient) {}

  async erase(documentId: string, reason: ErasureReason, proof: PasswordProof): Promise<void> {
    const body: ApiRequestBody<"documents_erase"> = { reason, ...passwordProofBody(proof) };
    try {
      await this.httpClient.post(API_ENDPOINTS.DOCUMENTS.ERASE(documentId), body);
    } catch (error) {
      if (isUnreadableSuccess(error)) return;
      throw error;
    }
  }
}
