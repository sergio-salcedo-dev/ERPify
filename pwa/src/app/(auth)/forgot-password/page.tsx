import type { Metadata } from "next";
import { ForgotPasswordForm } from "../_components/ForgotPasswordForm";

export const metadata: Metadata = {
  title: "Reset your password",
};

export default function ForgotPasswordPage() {
  return (
    <div lang="en">
      <ForgotPasswordForm />
    </div>
  );
}
