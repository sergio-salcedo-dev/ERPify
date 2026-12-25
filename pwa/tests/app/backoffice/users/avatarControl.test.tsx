import { beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, screen, waitFor } from "@testing-library/react";
import { renderWithIntl } from "../../../_intl";
import { AvatarControl } from "@/app/backoffice/_components/AvatarControl";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";

/**
 * The avatar control: the owner's own picker over the owner-scoped avatar route. The client never
 * holds an image id — presence is a flag, and a replaced avatar gets a new URL through a revision.
 */

const USER_ID = "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c";
const AVATAR_PATH = `/api/v1/backoffice/users/${USER_ID}/avatar`;
const ANSWERED_ID = "0190e2e5-5050-7050-8050-0000000000aa";
const PREFIX = "avatar";

const upload = vi.hoisted(() => vi.fn());
const remove = vi.hoisted(() => vi.fn());
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: {
    get: (token: string) => {
      if (token === "ImageUploader") return { upload, remove };
      throw new Error(`Unexpected container token: ${token}`);
    },
  },
}));

const PNG = () => new File([new Uint8Array([137, 80, 78, 71])], "me.png", { type: "image/png" });

function renderControl(hasAvatar?: boolean, onHoldsChange?: (holds: boolean) => void) {
  return renderWithIntl(
    <AvatarControl
      userId={USER_ID}
      email="ada.lovelace@erpify.test"
      hasAvatar={hasAvatar}
      onHoldsChange={onHoldsChange}
      testIdPrefix={PREFIX}
    />,
  );
}

function pick(file: File): void {
  fireEvent.change(screen.getByTestId(`${PREFIX}__input`), { target: { files: [file] } });
}

function previewSrc(): string | null {
  return screen.getByTestId(`${PREFIX}__preview__image`).getAttribute("src");
}

describe("AvatarControl", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    upload.mockResolvedValue({ imageId: ANSWERED_ID });
    remove.mockResolvedValue(undefined);
  });

  describe("when the user is known to hold an avatar", () => {
    it("previews it from the owner route and offers replace and remove", () => {
      renderControl(true);

      expect(previewSrc()).toBe(AVATAR_PATH);
      expect(screen.getByTestId(`${PREFIX}__pick`)).toHaveTextContent("Replace avatar");
      expect(screen.getByTestId(`${PREFIX}__remove`)).toBeInTheDocument();
    });

    it("shows the initials monogram when the bytes cannot be read, and offers upload", async () => {
      renderControl(true);

      fireEvent.error(screen.getByTestId(`${PREFIX}__preview__image`));

      expect(screen.queryByTestId(`${PREFIX}__preview__image`)).not.toBeInTheDocument();
      expect(screen.getByTestId(`${PREFIX}__preview__placeholder`)).toHaveTextContent("AD");
    });
  });

  describe("when the user is known to hold none", () => {
    it("requests no image, shows the monogram and offers upload only", () => {
      renderControl(false);

      expect(screen.queryByTestId(`${PREFIX}__preview__image`)).not.toBeInTheDocument();
      expect(screen.getByTestId(`${PREFIX}__preview__placeholder`)).toHaveTextContent("AD");
      expect(screen.getByTestId(`${PREFIX}__pick`)).toHaveTextContent("Upload avatar");
      expect(screen.queryByTestId(`${PREFIX}__remove`)).not.toBeInTheDocument();
    });
  });

  describe("when presence is not known (the user's own profile)", () => {
    it("tries the owner route, and offers replace and remove once the bytes load", () => {
      renderControl();
      expect(previewSrc()).toBe(AVATAR_PATH);
      expect(screen.queryByTestId(`${PREFIX}__remove`)).not.toBeInTheDocument();

      fireEvent.load(screen.getByTestId(`${PREFIX}__preview__image`));

      expect(screen.getByTestId(`${PREFIX}__pick`)).toHaveTextContent("Replace avatar");
      expect(screen.getByTestId(`${PREFIX}__remove`)).toBeInTheDocument();
    });

    it("falls back to the monogram and upload when the read finds none", () => {
      renderControl();

      fireEvent.error(screen.getByTestId(`${PREFIX}__preview__image`));

      expect(screen.getByTestId(`${PREFIX}__preview__placeholder`)).toHaveTextContent("AD");
      expect(screen.getByTestId(`${PREFIX}__pick`)).toHaveTextContent("Upload avatar");
      expect(screen.queryByTestId(`${PREFIX}__remove`)).not.toBeInTheDocument();
    });
  });

  describe("writing", () => {
    it("uploads to the user's own avatar route and previews the new bytes at a new URL", async () => {
      renderControl(false);

      pick(PNG());

      await waitFor(() => expect(previewSrc()).toBe(`${AVATAR_PATH}?v=1`));
      expect(upload).toHaveBeenCalledTimes(1);
      expect(upload.mock.calls[0][0]).toBe(AVATAR_PATH);
      expect(screen.getByTestId(`${PREFIX}__remove`)).toBeInTheDocument();
    });

    it("never carries the image id the write answered into the URL or the page", async () => {
      renderControl(false);

      pick(PNG());

      await waitFor(() => expect(previewSrc()).toContain("?v=1"));
      expect(previewSrc()).not.toContain(ANSWERED_ID);
      expect(document.body.innerHTML).not.toContain(ANSWERED_ID);
    });

    it("gives every replacement a URL the browser has not loaded", async () => {
      renderControl(true);

      pick(PNG());
      await waitFor(() => expect(previewSrc()).toBe(`${AVATAR_PATH}?v=1`));
      pick(PNG());
      await waitFor(() => expect(previewSrc()).toBe(`${AVATAR_PATH}?v=2`));

      expect(upload).toHaveBeenCalledTimes(2);
    });

    it("recovers a preview that had failed once a new avatar is uploaded", async () => {
      renderControl(true);
      fireEvent.error(screen.getByTestId(`${PREFIX}__preview__image`));

      pick(PNG());

      await waitFor(() => expect(previewSrc()).toBe(`${AVATAR_PATH}?v=1`));
    });

    it("removes through the same route and falls back to the monogram, without a read", async () => {
      renderControl(true);

      fireEvent.click(screen.getByTestId(`${PREFIX}__remove`));

      await waitFor(() =>
        expect(screen.queryByTestId(`${PREFIX}__remove`)).not.toBeInTheDocument(),
      );
      expect(remove).toHaveBeenCalledWith(AVATAR_PATH);
      expect(screen.queryByTestId(`${PREFIX}__preview__image`)).not.toBeInTheDocument();
      expect(screen.getByTestId(`${PREFIX}__preview__placeholder`)).toHaveTextContent("AD");
      expect(screen.getByTestId(`${PREFIX}__pick`)).toHaveTextContent("Upload avatar");
    });

    it("tells its owner what a write left held, and nothing for a read", async () => {
      const onHoldsChange = vi.fn();
      renderControl(true, onHoldsChange);
      fireEvent.error(screen.getByTestId(`${PREFIX}__preview__image`));
      expect(onHoldsChange).not.toHaveBeenCalled();

      pick(PNG());
      await waitFor(() => expect(onHoldsChange).toHaveBeenLastCalledWith(true));
      fireEvent.click(screen.getByTestId(`${PREFIX}__remove`));

      await waitFor(() => expect(onHoldsChange).toHaveBeenLastCalledWith(false));
      expect(onHoldsChange).toHaveBeenCalledTimes(2);
    });

    it("can upload again after a removal", async () => {
      renderControl(true);
      fireEvent.click(screen.getByTestId(`${PREFIX}__remove`));
      await waitFor(() =>
        expect(screen.queryByTestId(`${PREFIX}__preview__image`)).not.toBeInTheDocument(),
      );

      pick(PNG());

      await waitFor(() => expect(previewSrc()).toBe(`${AVATAR_PATH}?v=1`));
    });
  });

  describe("failures", () => {
    it("names a refused upload in the field's own words and keeps the avatar on file", async () => {
      upload.mockRejectedValue(
        new HttpError({
          type: "image-unsupported-type",
          title: "Server title",
          status: 415,
          instance: "01H-instance",
          "correlation-id": "01H-correlation",
        }),
      );
      renderControl(true);

      pick(PNG());

      const error = await screen.findByTestId(`${PREFIX}__error`);
      expect(error).toHaveTextContent("supported image format");
      expect(error).toHaveTextContent("me.png");
      expect(previewSrc()).toBe(AVATAR_PATH);
    });

    it("keeps the avatar shown and the remove action when a removal fails", async () => {
      remove.mockRejectedValue(
        new HttpError({
          type: "forbidden",
          title: "Forbidden",
          status: 403,
          instance: "01H-instance",
          "correlation-id": "01H-correlation",
        }),
      );
      renderControl(true);

      fireEvent.click(screen.getByTestId(`${PREFIX}__remove`));

      expect(await screen.findByTestId(`${PREFIX}__error`)).toBeInTheDocument();
      expect(previewSrc()).toBe(AVATAR_PATH);
      expect(screen.getByTestId(`${PREFIX}__remove`)).toBeInTheDocument();
    });
  });

  it("refuses an unsafe API base rather than loading from it", () => {
    vi.stubEnv("NEXT_PUBLIC_API_BASE_URL", "javascript:alert(1)//");
    try {
      renderControl(true);

      expect(screen.queryByTestId(`${PREFIX}__preview__image`)).not.toBeInTheDocument();
    } finally {
      vi.unstubAllEnvs();
    }
  });
});
