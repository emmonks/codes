export const API_URL = "./api.php";
export const BASE_URL_PUBLICA = "http://192.168.254.54/filas";
export const POLL_MS = 1500;

export const LIMITE_POR_CATEGORIA = 200;

export const CATEGORIAS = {
  G: { codigo: "G", nome: "Geral", tecla: "1", cor: "#1d4ed8" },
  C: { codigo: "C", nome: "Cadastro", tecla: "2", cor: "#0f766e" },
  P: { codigo: "P", nome: "Prioritário", tecla: "3", cor: "#b91c1c" }
};

export const ORDEM_CATEGORIAS = ["G", "C", "P"];

export function hojeISO(data = new Date()) {
  const ano = data.getFullYear();
  const mes = String(data.getMonth() + 1).padStart(2, "0");
  const dia = String(data.getDate()).padStart(2, "0");
  return `${ano}-${mes}-${dia}`;
}

export function formatarSenha(cat, num) {
  return `${String(cat || "").toUpperCase()}-${String(Number(num) || 0).padStart(3, "0")}`;
}

export async function apiPost(acao, payload = {}) {
  const res = await fetch(`${API_URL}?acao=${encodeURIComponent(acao)}`, {
    method: "POST",
    credentials: "same-origin",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify(payload)
  });
  const data = await res.json();
  if (!res.ok || !data.ok) throw new Error(data.erro || `HTTP ${res.status}`);
  return data;
}

export async function apiEstado(dia = hojeISO()) {
  const res = await fetch(`${API_URL}?acao=estado&dia=${encodeURIComponent(dia)}`, {
    credentials: "same-origin",
    cache: "no-store"
  });
  const data = await res.json();
  if (!res.ok || !data.ok) throw new Error(data.erro || `HTTP ${res.status}`);
  return data;
}
