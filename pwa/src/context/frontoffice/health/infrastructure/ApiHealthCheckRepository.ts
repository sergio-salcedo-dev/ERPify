import { injectable, inject } from "inversify";
import { API_ENDPOINTS } from "../../../shared/http-client/infrastructure/ApiEndpoints";
import type { ApiResponseBody } from "../../../shared/http-client/infrastructure/apiContract.generated";
import type { HttpClient } from "../../../shared/http-client/domain/HttpClient";
import { HealthCheck } from "../domain/HealthCheck";
import type { HealthCheckRepository } from "../domain/HealthCheckRepository";

@injectable()
export class ApiHealthCheckRepository implements HealthCheckRepository {
  constructor(@inject("HttpClient") private readonly httpClient: HttpClient) {}

  async check(): Promise<HealthCheck> {
    const response = await this.httpClient.get<ApiResponseBody<"frontoffice_health", 200>>(
      API_ENDPOINTS.FRONTOFFICE.HEALTH,
    );

    return HealthCheck.fromPrimitives(response.data);
  }
}
