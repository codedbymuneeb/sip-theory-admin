"use client";

import Script from "next/script";
import { useEffect, useState } from "react";

type Cutout = {
  dataUrl: string;
  width: number;
  height: number;
};

type AdminProduct = {
  id: string;
  name: string;
  category: string;
  price: number;
  stock: number;
  active: boolean;
  cupImage?: string;
  ingredients: string[];
};

const INITIAL_PRODUCTS: AdminProduct[] = [
  { id: "matcha", name: "Matcha Ritual", category: "Matcha", price: 650, stock: 25, active: true, ingredients: [] },
  { id: "caramel-coffee", name: "Caramel Cloud (Coffee)", category: "Coffee", price: 600, stock: 25, active: true, ingredients: [] },
  { id: "caramel", name: "Caramel Cloud (Frappé)", category: "Frappés", price: 700, stock: 24, active: true, ingredients: [] },
  { id: "strawberry", name: "Strawberry Crush", category: "Frappés", price: 680, stock: 25, active: true, ingredients: [] },
  { id: "mango", name: "Tropical Escape", category: "Fruit Refreshers", price: 620, stock: 25, active: true, ingredients: [] },
  { id: "berry", name: "Berry Dream", category: "Fruit Refreshers", price: 640, stock: 25, active: true, ingredients: [] },
  { id: "mocha", name: "Midnight Mocha", category: "Coffee", price: 720, stock: 25, active: true, ingredients: [] },
  { id: "mint-margarita", name: "Mint Margarita", category: "Fruit Refreshers", price: 520, stock: 25, active: true, ingredients: [] },
  { id: "pista-kulfi", name: "Pista Kulfi", category: "Ice Cream", price: 580, stock: 25, active: true, ingredients: [] },
  { id: "cookies-cream", name: "Cookies & Cream", category: "Ice Cream", price: 560, stock: 25, active: true, ingredients: [] },
  { id: "caramel-biscuit", name: "Caramel Biscuit", category: "Ice Cream", price: 620, stock: 25, active: true, ingredients: [] },
  { id: "coconut", name: "Coconut", category: "Ice Cream", price: 590, stock: 25, active: true, ingredients: [] },
  { id: "kesar-rose", name: "Kesar Rose", category: "Ice Cream", price: 640, stock: 25, active: true, ingredients: [] },
];

declare global {
  interface Window {
    SipIngredientSplitter?: {
      splitIngredientsImage: (source: File | string) => Promise<{
        ok: boolean;
        warning: string;
        cutouts: Cutout[];
        assigned: (number | null)[];
      }>;
    };
  }
}

const SLOT_LABELS = ["Top Left", "Bottom Left", "Right", "4th Circle Icon (optional)"];
const STORE_URL = process.env.NEXT_PUBLIC_STORE_URL || "https://sip-theory-one.vercel.app";

export default function AdminPortal() {
  const [authChecked, setAuthChecked] = useState(false);
  const [userEmail, setUserEmail] = useState<string | null>(null);
  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [authError, setAuthError] = useState("");
  const [authLoading, setAuthLoading] = useState(false);

  const [tab, setTab] = useState<"dashboard" | "products" | "orders">("dashboard");
  const [products, setProducts] = useState<AdminProduct[]>(INITIAL_PRODUCTS);
  const [search, setSearch] = useState("");

  // Product form & auto-cutout state
  const [pName, setPName] = useState("");
  const [pCat, setPCat] = useState("Matcha");
  const [pPrice, setPPrice] = useState("650");
  const [pStock, setPStock] = useState("25");
  const [cutouts, setCutouts] = useState<Cutout[]>([]);
  const [assigned, setAssigned] = useState<(number | null)[]>([null, null, null, null]);
  const [activeSlot, setActiveSlot] = useState(0);
  const [warning, setWarning] = useState("");
  const [flash, setFlash] = useState("");

  useEffect(() => {
    fetch("/api/auth", { cache: "no-store" })
      .then((r) => r.json())
      .then((d) => {
        if (d.authenticated) setUserEmail(d.email);
      })
      .finally(() => setAuthChecked(true));

    try {
      const saved = localStorage.getItem("sip-admin-products");
      if (saved) {
        const parsed = JSON.parse(saved);
        if (Array.isArray(parsed) && parsed.length) setProducts(parsed);
      }
    } catch {}
  }, []);

  useEffect(() => {
    try {
      localStorage.setItem("sip-admin-products", JSON.stringify(products));
    } catch {}
  }, [products]);

  const handleLogin = async (e: React.FormEvent) => {
    e.preventDefault();
    setAuthError("");
    setAuthLoading(true);
    try {
      const res = await fetch("/api/auth", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ action: "login", email, password }),
      });
      const data = await res.json();
      if (!res.ok) {
        setAuthError(data.error || "Login failed.");
      } else {
        setUserEmail(data.email);
        setPassword("");
      }
    } catch {
      setAuthError("Could not reach auth server.");
    } finally {
      setAuthLoading(false);
    }
  };

  const handleLogout = async () => {
    await fetch("/api/auth", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ action: "logout" }),
    });
    setUserEmail(null);
  };

  const handleCollageUpload = async (file: File | undefined) => {
    if (!file || !window.SipIngredientSplitter) return;
    setWarning("Detecting separate ingredient cutouts…");
    try {
      const res = await window.SipIngredientSplitter.splitIngredientsImage(file);
      if (!res.ok) {
        setCutouts([]);
        setAssigned([null, null, null, null]);
        setWarning(res.warning);
        return;
      }
      setCutouts(res.cutouts);
      setAssigned(res.assigned);
      setActiveSlot(0);
      setWarning(res.warning || "");
    } catch {
      setWarning("Could not split image. Please upload a transparent PNG or WebP.");
    }
  };

  const saveProduct = (e: React.FormEvent) => {
    e.preventDefault();
    if (!pName.trim()) return;
    const id = pName.trim().toLowerCase().replace(/[^a-z0-9]+/g, "-");
    const ingUrls = assigned
      .map((idx) => (idx !== null && cutouts[idx] ? cutouts[idx].dataUrl : null))
      .filter((u): u is string => Boolean(u));
    const newProd: AdminProduct = {
      id,
      name: pName.trim(),
      category: pCat,
      price: Math.max(1, Number(pPrice) || 600),
      stock: Math.max(0, Number(pStock) || 0),
      active: true,
      ingredients: ingUrls,
    };
    setProducts((prev) => [newProd, ...prev.filter((p) => p.id !== id)]);
    setPName("");
    setCutouts([]);
    setAssigned([null, null, null, null]);
    setWarning("");
    setFlash(`Saved "${newProd.name}" with ${ingUrls.length} cutout(s).`);
    setTimeout(() => setFlash(""), 3500);
  };

  const filtered = products.filter(
    (p) =>
      p.name.toLowerCase().includes(search.toLowerCase()) ||
      p.category.toLowerCase().includes(search.toLowerCase())
  );

  if (!authChecked) {
    return (
      <div className="grid min-h-screen place-items-center bg-[#171311] text-[#c8e64a]">
        Loading SIP THEORY Admin…
      </div>
    );
  }

  if (!userEmail) {
    return (
      <div className="grid min-h-screen place-items-center bg-[radial-gradient(circle_at_30%_20%,#2d251f,#171311)] p-6">
        <div className="w-full max-w-md rounded-3xl bg-[#fbf7f0] p-8 shadow-2xl">
          <div className="mb-3 flex h-11 w-11 items-center justify-center rounded-full bg-[#171311] text-xs font-black text-[#c8e64a]">
            SIP
          </div>
          <h1 className="text-2xl font-black tracking-tight text-[#1c140f]">SIP THEORY Admin</h1>
          <p className="mt-1 text-xs text-[#6b6158]">Sign in with your staff credentials to manage products, ingredients & orders.</p>

          {authError && (
            <div className="mt-4 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs font-bold text-red-700">
              {authError}
            </div>
          )}

          <form onSubmit={handleLogin} className="mt-5 space-y-4">
            <div>
              <label className="text-[11px] font-extrabold tracking-wider text-[#6b6158] uppercase">Admin Email</label>
              <input
                type="email"
                required
                value={email}
                onChange={(e) => setEmail(e.target.value)}
                placeholder="admin@siptheory.demo"
                className="mt-1 w-full rounded-xl border border-black/20 bg-white px-3.5 py-2.5 text-sm outline-none focus:border-[#171311]"
              />
            </div>
            <div>
              <label className="text-[11px] font-extrabold tracking-wider text-[#6b6158] uppercase">Password</label>
              <input
                type="password"
                required
                value={password}
                onChange={(e) => setPassword(e.target.value)}
                className="mt-1 w-full rounded-xl border border-black/20 bg-white px-3.5 py-2.5 text-sm outline-none focus:border-[#171311]"
              />
            </div>
            <button
              type="submit"
              disabled={authLoading}
              className="w-full rounded-full bg-[#171311] py-3 text-xs font-black tracking-widest text-[#c8e64a] uppercase hover:brightness-110 disabled:opacity-50"
            >
              {authLoading ? "Signing in…" : "Sign In →"}
            </button>
          </form>

          <a
            href={STORE_URL}
            target="_blank"
            rel="noreferrer"
            className="mt-5 block text-center text-xs font-bold text-[#6b6158] underline"
          >
            Open Live Customer Website ↗
          </a>
        </div>
      </div>
    );
  }

  const activeCount = products.filter((p) => p.active).length;
  const lowStockCount = products.filter((p) => p.stock <= 5).length;

  return (
    <div className="flex min-h-screen bg-[#fbf7f0] text-[#1c140f]">
      <Script src="/js/ingredient-splitter.js" strategy="afterInteractive" />

      {/* Sidebar */}
      <aside className="sticky top-0 flex h-screen w-60 shrink-0 flex-col bg-[#171311] p-5 text-white max-md:hidden">
        <div className="mb-6 flex items-center gap-3 border-b border-white/10 pb-5">
          <div className="grid h-10 w-10 place-items-center rounded-full bg-[#c8e64a] text-xs font-black text-[#171311]">
            SIP
          </div>
          <div>
            <div className="text-sm font-black tracking-widest">SIP THEORY</div>
            <div className="text-[11px] text-white/55">Admin Portal</div>
          </div>
        </div>
        <nav className="flex flex-1 flex-col gap-1.5">
          {(["dashboard", "products", "orders"] as const).map((t) => (
            <button
              key={t}
              onClick={() => setTab(t)}
              className={`rounded-xl px-3.5 py-2.5 text-left text-xs font-extrabold uppercase tracking-wider transition ${
                tab === t ? "bg-[#c8e64a] text-[#171311]" : "text-white/75 hover:bg-white/10"
              }`}
            >
              {t === "dashboard" ? "📊 Dashboard" : t === "products" ? "🥤 Products & Cutouts" : "🧾 Orders"}
            </button>
          ))}
        </nav>
        <div className="space-y-2 border-t border-white/10 pt-4">
          <a
            href={STORE_URL}
            target="_blank"
            rel="noreferrer"
            className="block rounded-xl border border-white/20 px-3 py-2 text-center text-xs font-bold text-[#c8e64a] hover:bg-white/10"
          >
            Live Storefront ↗
          </a>
          <button
            onClick={handleLogout}
            className="w-full rounded-xl bg-white/10 px-3 py-2 text-xs font-bold text-white/80 hover:bg-white/20"
          >
            Logout
          </button>
        </div>
      </aside>

      {/* Main Content */}
      <div className="min-w-0 flex-1">
        <header className="sticky top-0 z-20 flex items-center justify-between gap-4 border-b border-black/10 bg-white px-6 py-4">
          <div>
            <p className="text-[10px] font-extrabold tracking-[0.2em] text-[#6b6158] uppercase">SIP THEORY · Staff Portal</p>
            <h1 className="text-xl font-black">
              {tab === "dashboard" ? "Overview Dashboard" : tab === "products" ? "Products & Ingredient Cutouts" : "Orders Monitor"}
            </h1>
          </div>
          <div className="flex items-center gap-3">
            <span className="rounded-full border border-black/10 bg-[#fbf7f0] px-3 py-1 text-xs font-bold">
              {userEmail}
            </span>
            <button onClick={handleLogout} className="rounded-full border border-black/15 px-3 py-1 text-xs font-bold md:hidden">
              Logout
            </button>
          </div>
        </header>

        <main className="mx-auto max-w-6xl p-6">
          {flash && (
            <div className="mb-4 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-xs font-bold text-emerald-800">
              {flash}
            </div>
          )}

          {tab === "dashboard" && (
            <>
              <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <div className="rounded-2xl bg-[#171311] p-5 text-white">
                  <div className="text-[10px] font-extrabold tracking-widest text-white/60 uppercase">Total Menu Items</div>
                  <div className="mt-2 text-3xl font-black text-[#c8e64a]">{products.length}</div>
                </div>
                <div className="rounded-2xl border border-black/10 bg-white p-5">
                  <div className="text-[10px] font-extrabold tracking-widest text-[#6b6158] uppercase">Active Products</div>
                  <div className="mt-2 text-3xl font-black">{activeCount}</div>
                </div>
                <div className="rounded-2xl border border-black/10 bg-white p-5">
                  <div className="text-[10px] font-extrabold tracking-widest text-[#6b6158] uppercase">Low Stock Alerts</div>
                  <div className="mt-2 text-3xl font-black text-red-600">{lowStockCount}</div>
                </div>
                <div className="rounded-2xl border border-black/10 bg-white p-5">
                  <div className="text-[10px] font-extrabold tracking-widest text-[#6b6158] uppercase">Database Mode</div>
                  <div className="mt-2 text-sm font-black text-amber-700">Cloud Demo Ready</div>
                  <div className="mt-1 text-[11px] text-[#6b6158]">Connect cloud MySQL/Postgres for cross-device sync.</div>
                </div>
              </div>

              <div className="mt-6 rounded-2xl border border-black/10 bg-white p-6">
                <h2 className="text-base font-black">Deployment Status</h2>
                <p className="mt-1 text-xs text-[#6b6158]">
                  Customer storefront &amp; Admin Portal are deployed as separate Vercel projects backed by separate GitHub repositories.
                </p>
                <div className="mt-4 flex flex-wrap gap-2">
                  <button onClick={() => setTab("products")} className="rounded-full bg-[#c8e64a] px-4 py-2 text-xs font-black text-[#171311]">
                    Manage Products &amp; Cutouts →
                  </button>
                  <a href={STORE_URL} target="_blank" rel="noreferrer" className="rounded-full border border-black/20 px-4 py-2 text-xs font-bold">
                    Open Customer Website ↗
                  </a>
                </div>
              </div>
            </>
          )}

          {tab === "products" && (
            <div className="space-y-6">
              <form onSubmit={saveProduct} className="rounded-2xl border border-black/10 bg-white p-6">
                <h2 className="text-base font-black">Add Product + Auto-Split Ingredient Cutouts</h2>
                <div className="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                  <input
                    required
                    value={pName}
                    onChange={(e) => setPName(e.target.value)}
                    placeholder="Product Name"
                    className="rounded-xl border border-black/20 px-3 py-2 text-sm"
                  />
                  <select value={pCat} onChange={(e) => setPCat(e.target.value)} className="rounded-xl border border-black/20 px-3 py-2 text-sm">
                    <option>Matcha</option>
                    <option>Coffee</option>
                    <option>Frappés</option>
                    <option>Fruit Refreshers</option>
                    <option>Ice Cream</option>
                  </select>
                  <input type="number" min="1" value={pPrice} onChange={(e) => setPPrice(e.target.value)} placeholder="Price PKR" className="rounded-xl border border-black/20 px-3 py-2 text-sm" />
                  <input type="number" min="0" value={pStock} onChange={(e) => setPStock(e.target.value)} placeholder="Stock Qty" className="rounded-xl border border-black/20 px-3 py-2 text-sm" />
                </div>

                <div className="mt-4 rounded-xl border border-black/10 bg-[#fbf7f0] p-4">
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <div>
                      <div className="text-xs font-black">Automatic Ingredient Cutout Splitter</div>
                      <div className="text-[11px] text-[#6b6158]">Upload ONE transparent PNG/WebP containing separate objects.</div>
                    </div>
                    <label className="cursor-pointer rounded-full bg-[#171311] px-4 py-2 text-xs font-bold text-[#c8e64a]">
                      Upload Collage PNG
                      <input type="file" accept=".png,.webp" className="hidden" onChange={(e) => handleCollageUpload(e.target.files?.[0])} />
                    </label>
                  </div>

                  {warning && (
                    <div className="mt-3 rounded-lg bg-amber-100 px-3 py-2 text-xs font-bold text-amber-900">
                      {warning}
                    </div>
                  )}

                  <div className="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    {SLOT_LABELS.map((label, sIdx) => {
                      const cIdx = assigned[sIdx];
                      const cut = cIdx !== null ? cutouts[cIdx] : null;
                      return (
                        <div
                          key={label}
                          onClick={() => setActiveSlot(sIdx)}
                          className={`cursor-pointer rounded-xl border-2 bg-white p-3 transition ${
                            activeSlot === sIdx ? "border-[#171311] ring-2 ring-[#c8e64a]" : "border-black/10"
                          }`}
                        >
                          <div className="text-[10px] font-extrabold tracking-wider text-[#6b6158] uppercase">{label}</div>
                          {cut ? (
                            <img src={cut.dataUrl} alt={label} className="mt-2 h-14 w-14 object-contain" />
                          ) : (
                            <div className="mt-2 text-xs text-[#6b6158]">Empty</div>
                          )}
                        </div>
                      );
                    })}
                  </div>

                  {cutouts.length > 0 && (
                    <div className="mt-3 border-t border-black/10 pt-3">
                      <div className="mb-2 text-[10px] font-extrabold tracking-wider text-[#6b6158] uppercase">
                        Detected Cutouts ({cutouts.length}) — click a position above, then click a cutout to swap:
                      </div>
                      <div className="flex flex-wrap gap-2">
                        {cutouts.map((c, idx) => (
                          <button
                            key={idx}
                            type="button"
                            onClick={() => setAssigned((prev) => prev.map((v, i) => (i === activeSlot ? idx : v)))}
                            className="rounded-lg border border-black/15 bg-white p-1.5 hover:border-[#171311]"
                          >
                            <img src={c.dataUrl} alt={`Cutout ${idx + 1}`} className="h-11 w-11 object-contain" />
                          </button>
                        ))}
                      </div>
                    </div>
                  )}
                </div>

                <div className="mt-4 flex justify-end">
                  <button type="submit" className="rounded-full bg-[#c8e64a] px-6 py-2.5 text-xs font-black text-[#171311] uppercase">
                    + Save Product
                  </button>
                </div>
              </form>

              <div className="rounded-2xl border border-black/10 bg-white p-6">
                <div className="mb-4 flex flex-wrap items-center justify-between gap-2">
                  <h2 className="text-base font-black">All Products ({filtered.length})</h2>
                  <input
                    value={search}
                    onChange={(e) => setSearch(e.target.value)}
                    placeholder="Search products…"
                    className="rounded-full border border-black/15 px-4 py-1.5 text-xs"
                  />
                </div>
                <div className="overflow-x-auto">
                  <table className="w-full text-left text-xs">
                    <thead>
                      <tr className="border-b border-black/10 text-[10px] font-extrabold tracking-wider text-[#6b6158] uppercase">
                        <th className="py-2 pr-4">Product</th>
                        <th className="py-2 pr-4">Category</th>
                        <th className="py-2 pr-4">Price</th>
                        <th className="py-2 pr-4">Stock</th>
                        <th className="py-2 pr-4">Cutouts</th>
                        <th className="py-2">Status</th>
                      </tr>
                    </thead>
                    <tbody>
                      {filtered.map((p) => (
                        <tr key={p.id} className="border-b border-black/5">
                          <td className="py-3 pr-4 font-bold">{p.name}</td>
                          <td className="py-3 pr-4">{p.category}</td>
                          <td className="py-3 pr-4 font-bold">Rs {p.price}</td>
                          <td className="py-3 pr-4">{p.stock}</td>
                          <td className="py-3 pr-4">
                            <div className="flex gap-1">
                              {p.ingredients.map((url, idx) => (
                                <img key={idx} src={url} alt="" className="h-7 w-7 rounded-md border border-black/10 object-contain" />
                              ))}
                              {p.ingredients.length === 0 && <span className="text-[#6b6158]">Built-in</span>}
                            </div>
                          </td>
                          <td className="py-3">
                            <button
                              onClick={() => setProducts((prev) => prev.map((x) => (x.id === p.id ? { ...x, active: !x.active } : x)))}
                              className={`rounded-full px-2.5 py-0.5 text-[10px] font-extrabold ${
                                p.active ? "bg-emerald-100 text-emerald-800" : "bg-neutral-200 text-neutral-600"
                              }`}
                            >
                              {p.active ? "Active" : "Hidden"}
                            </button>
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              </div>
            </div>
          )}

          {tab === "orders" && (
            <div className="rounded-2xl border border-black/10 bg-white p-6">
              <h2 className="text-base font-black">Orders Queue</h2>
              <p className="mt-2 text-xs text-[#6b6158]">
                Legacy PHP/MySQL order management files are preserved inside <code>admin/</code>, <code>backend/</code>, and <code>database/</code> in this repository. Connect a cloud database to stream live Vercel orders here.
              </p>
            </div>
          )}
        </main>
      </div>
    </div>
  );
}
