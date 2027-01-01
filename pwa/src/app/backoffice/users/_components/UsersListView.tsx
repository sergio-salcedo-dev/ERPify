"use client";

import { useMemo, useState } from "react";
import Link from "next/link";
import { useTranslations } from "next-intl";
import { UserPlus } from "lucide-react";
import type { User } from "@/context/backoffice/user/domain/User";
import type { UserInput } from "@/context/backoffice/user/domain/UserRepository";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { useQueryState } from "@/context/shared/resource/application/createQueryState";
import { useResourceList } from "@/context/shared/resource/application/useResourceList";
import { ViewStatus } from "@/context/shared/view-state/domain/ViewState";
import {
  AsyncBoundary,
  LIST_DENSITY_STORAGE_KEY,
  ListDisplayToggles,
  MutationError,
  unknownOutcomeWords,
  RecordSheet,
  isListDensity,
} from "@/components/erpify";
import type { DataTableSort, ListDensity } from "@/components/erpify";
import { Button } from "@/components/ui/button";
import { buttonVariants } from "@/components/ui/button-variants";
import { cn } from "@/components/cn";
import { safeHref } from "@/context/shared/navigation/domain/safeHref";
import { useStoredPreference } from "@/context/shared/storage/infrastructure/useStoredPreference";
import { useDateTimeProvider } from "@/context/shared/date-time-provider/infrastructure/useDateTimeProvider";
import { Can } from "@/context/shared/access/infrastructure/ui";
import { Permission } from "@/context/shared/access/domain/Permission";
import type { InvitationAct, OnInvitationActionFailed } from "../_lib/invitationActs";
import { UsersTable } from "./UsersTable";
import { UsersCards } from "./UsersCards";
import { UsersStackedList } from "./UsersStackedList";
import { UsersFilters } from "./UsersFilters";
import { UsersPagination } from "./UsersPagination";
import { UsersViewToggle, type UsersView } from "./UsersViewToggle";
import { UsersColumnPicker } from "./UsersColumnPicker";
import { UsersListSkeleton } from "./UsersListSkeleton";
import { UsersEmptyFiltered } from "./UsersEmptyFiltered";
import { UserStatusBadge } from "./UserStatusBadge";
import { RolesBadges } from "./RolesBadges";
import {
  DEFAULT_SORT,
  EMPTY_FILTER,
  hasActiveFilter,
  isDefaultSort,
  type UsersFilter,
  type UsersSort,
} from "../_lib/usersFilterSort";
import { toUserFilters, toUserSort } from "../_lib/usersSearchCriteria";
import { USERS_PAGE_SIZE_DEFAULT, isUsersPageSize } from "../_lib/paginate";
import {
  DEFAULT_VISIBLE_COLUMNS,
  USERS_COLUMNS_STORAGE_KEY,
  isStoredColumnsValue,
  parseColumns,
  serializeColumns,
  type UserColumnKey,
} from "../_lib/userColumns";
import { useUsersListCopy } from "../_lib/useUsersListCopy";
import { userRoutes } from "../_lib/userRoutes";

const USERS_VIEW_STORAGE_KEY = "erpify:users-view";
const DEFAULT_VIEW: UsersView = "table";

function isUsersView(value: unknown): value is UsersView {
  return value === "table" || value === "cards";
}

/**
 * Owns the users list read path. Mounted only by the `users.read` gate, so its
 * hooks — and the request they issue — never run for a session without the
 * permission, which keeps false `ACCESS_DENIED` rows out of the audit trail.
 * The gate suppresses the request; it does not authorize. `users.read` is
 * enforced by the API on the endpoint, and that remains the only control.
 */
export function UsersListView() {
  const t = useTranslations("users");
  const copy = useUsersListCopy();
  const dates = useDateTimeProvider();
  const query = useQueryState<UsersFilter>({
    emptyFilter: EMPTY_FILTER,
    defaultSort: toUserSort(DEFAULT_SORT),
    defaultPageSize: USERS_PAGE_SIZE_DEFAULT,
  });

  const {
    state: boundaryState,
    items,
    paginationActions,
    problem,
    reload,
    silentReload,
    peekId,
    setPeekId,
    listContainerRef,
    refreshAnnouncement,
  } = useResourceList<User, UsersFilter, UserInput>({
    repositoryKey: "BackOfficeUserRepository",
    navigatorKey: "BackOfficeUserSearchNavigator",
    query,
    toCriteria: (currentFilter, sort, limit) => ({
      filters: toUserFilters(currentFilter),
      sort,
      limit,
    }),
    hasActiveFilter,
    getLabel: (user) => user.email,
    copy,
    rowFocusTestIds: (id) => [`users-table__row-${id}`, `users-stacked__row-${id}`],
  });

  const [view, setView] = useStoredPreference<UsersView>(
    USERS_VIEW_STORAGE_KEY,
    DEFAULT_VIEW,
    isUsersView,
  );
  const [density, setDensity] = useStoredPreference<ListDensity>(
    LIST_DENSITY_STORAGE_KEY,
    "compact",
    isListDensity,
  );
  // Column visibility persists as a CSV string (useStoredPreference is string-only).
  const [columnsRaw, setColumnsRaw] = useStoredPreference<string>(
    USERS_COLUMNS_STORAGE_KEY,
    serializeColumns(DEFAULT_VISIBLE_COLUMNS),
    isStoredColumnsValue,
  );
  const columns = useMemo(() => parseColumns(columnsRaw), [columnsRaw]);
  const setColumns = (next: UserColumnKey[]): void => setColumnsRaw(serializeColumns(next));

  // The table speaks `DataTableSort` ({columnId,direction}); the query holds the
  // backend-shaped `ResourceSort` ({field,direction}). Map at the boundary.
  const tableSort: UsersSort = query.sort
    ? { columnId: query.sort.field, direction: query.sort.direction }
    : null;
  const setTableSort = (next: DataTableSort | null): void =>
    query.setSort(next ? { field: next.columnId, direction: next.direction } : null);

  const { filter } = query;

  // Persistent surface for a failed row mutation, anchored above the list — the confirmation dialog closes
  // itself and never renders the failure. Kept apart from `useResourceList`'s delete-error state: that one
  // carries the focus-recovery bookkeeping of an optimistic removal, and nothing is removed here before the re-read.
  const [invitationFailure, setInvitationFailure] = useState<{
    problem: ProblemDetails;
    act: InvitationAct;
  } | null>(null);

  // Both invitation actions reconcile by re-reading: `silentReload` refreshes in place, without the loading skeleton
  // stealing the view, and the row of a revoked invitation is not in what comes back. Deferred rather than dropped when a read is already running: confirming during
  // a debounced filter fetch would otherwise report the revocation over a row still reading Invited.
  const onInvitationChanged = (): void => {
    setInvitationFailure(null);
    silentReload({ whenBusy: "defer" });
  };

  // A failure re-reads too. The row the action was offered on may simply be stale — the invitee accepted, or
  // another operator revoked first — and leaving it untouched would keep offering an action that answers 404
  // on every retry. Reconciling turns a confusing repeat into a visible state change beside the error.
  const onInvitationActionFailed: OnInvitationActionFailed = (problem, act) => {
    setInvitationFailure({ problem, act });
    silentReload({ whenBusy: "defer" });
  };

  // The banner names a row of the list that produced it, so a different list makes it a claim about nothing on
  // screen. Cleared while rendering the new query rather than from an effect, so no frame shows it over rows it
  // never described. Page navigation clears it at its own controls: the cursor lives inside the list hook and
  // changes nothing this component can compare here.
  const [bannerQuery, setBannerQuery] = useState({
    filter,
    sort: query.sort,
    pageSize: query.pageSize,
  });
  if (
    filter !== bannerQuery.filter ||
    query.sort !== bannerQuery.sort ||
    query.pageSize !== bannerQuery.pageSize
  ) {
    setBannerQuery({ filter, sort: query.sort, pageSize: query.pageSize });
    setInvitationFailure(null);
  }

  const goToPage = (navigate: () => void): void => {
    setInvitationFailure(null);
    navigate();
  };

  const peekUser = useMemo(() => items.find((user) => user.id === peekId) ?? null, [items, peekId]);

  const showFiltersToolbar =
    boundaryState === ViewStatus.READY || hasActiveFilter(filter) || !isDefaultSort(tableSort);

  return (
    <div
      ref={listContainerRef}
      tabIndex={-1}
      className="users-list mx-auto w-full max-w-[90rem] space-y-4 outline-none sm:space-y-6"
      data-testid="users-list"
      data-state={boundaryState}
    >
      <p
        className="sr-only"
        role="status"
        aria-live="polite"
        data-testid="users-list__refresh-status"
      >
        {refreshAnnouncement}
      </p>

      <header
        className="users-list__header flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between"
        data-testid="users-list__header"
      >
        <div className="users-list__heading min-w-0">
          <h1
            className="text-foreground text-xl font-semibold tracking-tight sm:text-2xl"
            data-testid="users-list__title"
          >
            {t("title")}
          </h1>
          <p className="text-muted-foreground mt-1 text-sm" data-testid="users-list__subtitle">
            {t("purpose")}
          </p>
        </div>

        <Can permission={Permission.USERS_INVITE}>
          <Link
            href={safeHref(userRoutes.invite)}
            className={cn(buttonVariants({ size: "sm" }), "shrink-0")}
            aria-label={t("invite.action")}
            title={t("invite.actionHint")}
            data-testid="users-list__invite-button"
          >
            <UserPlus className="size-4" aria-hidden="true" />
            {t("invite.action")}
          </Link>
        </Can>
      </header>

      {showFiltersToolbar ? (
        <UsersFilters
          filter={filter}
          onFilterChange={query.setFilter}
          sort={tableSort}
          onSortChange={setTableSort}
          onReset={query.reset}
          leading={
            items.length > 0 ? (
              <ListDisplayToggles
                view={view}
                viewToggle={<UsersViewToggle view={view} onViewChange={setView} />}
                density={density}
                onDensityChange={setDensity}
                columnPicker={
                  <UsersColumnPicker
                    visible={columns}
                    onChange={setColumns}
                    testId="users-list__columns"
                  />
                }
                testIdPrefix="users-list"
              />
            ) : undefined
          }
        />
      ) : null}

      {invitationFailure ? (
        <MutationError
          problem={invitationFailure.problem}
          words={unknownOutcomeWords(
            invitationFailure.problem,
            invitationFailure.act === "revoke"
              ? { title: t("revoke.unknown"), detail: t("revoke.unknownDetail") }
              : { title: t("resend.unknown"), detail: t("resend.unknownDetail") },
          )}
          onDismiss={() => setInvitationFailure(null)}
          testId="users-list__invitation-error"
        />
      ) : null}

      <AsyncBoundary
        state={boundaryState}
        data={items}
        error={problem ?? undefined}
        loading={<UsersListSkeleton view={view} rows={Math.min(query.pageSize, 8)} />}
        errorAction={
          <Button
            type="button"
            variant="outline"
            size="sm"
            onClick={() => {
              reload();
            }}
            title={t("list.retryHint")}
            aria-label={t("list.retryHint")}
            data-testid="users-list__retry"
          >
            {t("list.retry")}
          </Button>
        }
        emptyVariant="first-run"
        emptyHeading={t("list.empty")}
        emptyDescription={t("list.emptyHint")}
      >
        {() =>
          items.length === 0 ? (
            <UsersEmptyFiltered onReset={query.reset} />
          ) : (
            <>
              {view === "table" ? (
                <>
                  <UsersStackedList
                    users={items}
                    onUserPeek={setPeekId}
                    density={density}
                    onInvitationChanged={onInvitationChanged}
                    onInvitationActionFailed={onInvitationActionFailed}
                    focusOnRevoked={listContainerRef}
                    className="md:hidden"
                  />
                  <div className="hidden md:block">
                    <UsersTable
                      users={items}
                      visible={columns}
                      sort={tableSort}
                      onSortChange={setTableSort}
                      onUserPeek={setPeekId}
                      density={density}
                      onInvitationChanged={onInvitationChanged}
                      onInvitationActionFailed={onInvitationActionFailed}
                      focusOnRevoked={listContainerRef}
                    />
                  </div>
                </>
              ) : (
                <UsersCards
                  users={items}
                  density={density}
                  onInvitationChanged={onInvitationChanged}
                  onInvitationActionFailed={onInvitationActionFailed}
                  focusOnRevoked={listContainerRef}
                />
              )}
              <UsersPagination
                pageSize={
                  isUsersPageSize(query.pageSize) ? query.pageSize : USERS_PAGE_SIZE_DEFAULT
                }
                hasPrev={paginationActions.hasPrev}
                hasNext={paginationActions.hasNext}
                onPrev={() => goToPage(paginationActions.goPrev)}
                onNext={() => goToPage(paginationActions.goNext)}
                onPageSizeChange={query.setPageSize}
              />
            </>
          )
        }
      </AsyncBoundary>

      {peekUser ? (
        <RecordSheet
          open
          onOpenChange={(open) => {
            if (!open) setPeekId(null);
          }}
          title={peekUser.email}
          testId="users-list__peek"
          footer={
            <Link
              href={safeHref(userRoutes.detail(peekUser.id))}
              className={cn(buttonVariants({ variant: "outline", size: "sm" }))}
              aria-label={t("list.openDetail")}
              title={t("list.openHint", { email: peekUser.email })}
              data-testid="users-peek__detail-link"
            >
              {t("list.openDetail")}
            </Link>
          }
        >
          <dl className="users-peek space-y-3 text-sm">
            <div className="users-peek__field">
              <dt className="text-muted-foreground text-xs font-medium uppercase">
                {t("field.id")}
              </dt>
              <dd className="mt-0.5 font-mono text-xs break-all" data-testid="users-peek__id">
                {peekUser.id}
              </dd>
            </div>
            <div className="users-peek__field">
              <dt className="text-muted-foreground text-xs font-medium uppercase">
                {t("field.email")}
              </dt>
              <dd className="mt-0.5 break-words" data-testid="users-peek__email">
                {peekUser.email}
              </dd>
            </div>
            <div className="users-peek__field">
              <dt className="text-muted-foreground text-xs font-medium uppercase">
                {t("field.roles")}
              </dt>
              <dd className="mt-0.5">
                <RolesBadges roles={peekUser.roles} testId="users-peek__roles" />
              </dd>
            </div>
            <div className="users-peek__field">
              <dt className="text-muted-foreground text-xs font-medium uppercase">
                {t("field.status")}
              </dt>
              <dd className="mt-0.5">
                <UserStatusBadge status={peekUser.status} testId="users-peek__status" />
              </dd>
            </div>
            <div className="users-peek__field">
              <dt className="text-muted-foreground text-xs font-medium uppercase">
                {t("field.created")}
              </dt>
              <dd className="mt-0.5" data-testid="users-peek__created-at">
                {dates.formatIsoToLocalDateTime(peekUser.createdAt)}
              </dd>
            </div>
          </dl>
        </RecordSheet>
      ) : null}
    </div>
  );
}
