import type { Metadata } from "next";
import "./globals.css";

export const metadata: Metadata = {
  title: "SIP THEORY — Admin Portal",
  description: "Staff dashboard for SIP THEORY products, ingredients, orders and customers.",
};

export default function RootLayout({ children }: { children: React.ReactNode }) {
  return (
    <html lang="en">
      <body className="antialiased">{children}</body>
    </html>
  );
}
