import { NextRequest, NextResponse } from "next/server";
import crypto from "node:crypto";

const COOKIE_NAME = "sip_admin_session";

function signToken(email: string, secret: string): string {
  const payload = Buffer.from(JSON.stringify({ email, iat: Date.now() })).toString("base64url");
  const sig = crypto.createHmac("sha256", secret).update(payload).digest("base64url");
  return `${payload}.${sig}`;
}

function verifyToken(token: string, secret: string): { email: string } | null {
  const parts = token.split(".");
  if (parts.length !== 2) return null;
  const expected = crypto.createHmac("sha256", secret).update(parts[0]).digest("base64url");
  const a = Buffer.from(parts[1]);
  const b = Buffer.from(expected);
  if (a.length !== b.length || !crypto.timingSafeEqual(a, b)) return null;
  try {
    const parsed = JSON.parse(Buffer.from(parts[0], "base64url").toString("utf8"));
    return typeof parsed?.email === "string" ? { email: parsed.email } : null;
  } catch {
    return null;
  }
}

function getSecret() {
  return process.env.SIP_ADMIN_SECRET || process.env.SIP_ADMIN_PASS || "sip-theory-session-key";
}

export async function GET(req: NextRequest) {
  const tok = req.cookies.get(COOKIE_NAME)?.value || "";
  const verified = tok ? verifyToken(tok, getSecret()) : null;
  if (!verified) {
    return NextResponse.json({ authenticated: false, email: null }, { status: 200 });
  }
  return NextResponse.json({ authenticated: true, email: verified.email }, { status: 200 });
}

export async function POST(req: NextRequest) {
  const body = await req.json().catch(() => null);
  const action = String(body?.action || "login");

  if (action === "logout") {
    const res = NextResponse.json({ authenticated: false });
    res.cookies.set(COOKIE_NAME, "", { httpOnly: true, sameSite: "lax", path: "/", maxAge: 0 });
    return res;
  }

  const email = String(body?.email || "").trim().toLowerCase();
  const password = String(body?.password || "");
  const expectedEmail = (process.env.SIP_ADMIN_EMAIL || "").trim().toLowerCase();
  const expectedPass = process.env.SIP_ADMIN_PASS || "";

  if (!expectedEmail || !expectedPass) {
    return NextResponse.json({ error: "Admin credentials are not configured on the server." }, { status: 500 });
  }

  const emailOk = email === expectedEmail;
  const passA = Buffer.from(password);
  const passB = Buffer.from(expectedPass);
  const passOk = passA.length === passB.length && crypto.timingSafeEqual(passA, passB);

  if (!emailOk || !passOk) {
    return NextResponse.json({ error: "Invalid admin email or password." }, { status: 401 });
  }

  const token = signToken(email, getSecret());
  const res = NextResponse.json({ authenticated: true, email });
  res.cookies.set(COOKIE_NAME, token, {
    httpOnly: true,
    sameSite: "lax",
    secure: process.env.NODE_ENV === "production",
    path: "/",
    maxAge: 60 * 60 * 24,
  });
  return res;
}
