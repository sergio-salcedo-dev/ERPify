import { injectable, inject } from "inversify";
import { API_ENDPOINTS } from "../../../shared/http-client/infrastructure/ApiEndpoints";
import type { ApiResponseBody } from "../../../shared/http-client/infrastructure/apiContract.generated";
import type { HttpClient } from "../../../shared/http-client/domain/HttpClient";
import { HealthCheck } from "../domain/HealthCheck";
import type { HealthCheckRepository } from "../domain/HealthCheckRepository";

@injectable()
export class ApiDatabaseHealthCheckRepository implements HealthCheckRepository {
  constructor(@inject("HttpClient") private readonly httpClient: HttpClient) {}

  async check(): Promise<HealthCheck> {
    const response = await this.httpClient.get<ApiResponseBody<"backoffice_health_database", 200>>(
      API_ENDPOINTS.BACKOFFICE.HEALTH_DATABASE,
    );
    return HealthCheck.fromPrimitives(response.data);
  }
}
