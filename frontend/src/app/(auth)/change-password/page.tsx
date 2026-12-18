import type { Metadata } from "next";
import { ForcedPasswordChange } from "./forced-password-change";

export const metadata: Metadata = { title: "Set your password" };

export default function ChangePasswordPage() {
  return <ForcedPasswordChange />;
}
