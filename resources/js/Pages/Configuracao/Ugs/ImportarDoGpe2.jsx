/**
 * "Importar do GPE2" (lista de UGs): busca as gestoras do GPE2 do município para marcar quais
 * importar. Cada gestora marcada vira uma UG nova ou substitui uma UG existente do MESMO tipo
 * (sugerida pelo CNPJ); a que já tem UG só a atualiza. Só as UGs: organograma e usuários não mudam.
 */
import axios from 'axios';
import { router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import Modal from '../../../Components/Modal';
import Button from '../../../Components/Button';

const NOVA = '';

export default function ImportarDoGpe2({ show, onClose }) {
    const [previa, setPrevia] = useState(null);
    const [erro, setErro] = useState(null);
    const [marcadas, setMarcadas] = useState({}); // gestora_id => true
    const [ligacoes, setLigacoes] = useState({}); // gestora_id => ug_id ('' = UG nova)
    const [enviando, setEnviando] = useState(false);
    const todas = useRef(null);

    useEffect(() => {
        if (! show) return;
        setPrevia(null); setErro(null); setMarcadas({});
        axios.get('/configuracoes/ugs/importar-gpe2', { headers: { Accept: 'application/json' } })
            .then(({ data }) => {
                setPrevia(data);
                setLigacoes(Object.fromEntries(data.gestoras.map((g) => [g.id, g.ug_sugerida ? String(g.ug_sugerida) : NOVA])));
            })
            .catch((e) => setErro(e.response?.data?.message || 'Não foi possível ler as gestoras do GPE2. Tente novamente.'));
    }, [show]);

    const gestoras = previa?.gestoras ?? [];
    const qtd = gestoras.filter((g) => marcadas[g.id]).length;
    useEffect(() => {
        if (todas.current) todas.current.indeterminate = qtd > 0 && qtd < gestoras.length;
    }, [qtd, gestoras.length]);

    // Só substitui UG do mesmo tipo (gestora sem tipo, de base antiga do GPE2: qualquer uma).
    const substituiveis = (g) => (previa?.ugs_sem_gestora ?? []).filter((u) => ! g.tipo_id || u.tipo_id === g.tipo_id);
    // Uma UG só pode ser substituída por uma gestora: a escolhida numa linha fica desabilitada nas outras.
    const ugEmUso = (ugId, gestoraId) => gestoras.some((g) => g.id !== gestoraId && marcadas[g.id] && ligacoes[g.id] === String(ugId));

    const importar = () => {
        const escolhidas = gestoras.filter((g) => marcadas[g.id])
            .map((g) => ({ id: g.id, ug_id: g.ug_ligada ? null : (ligacoes[g.id] || null) }));
        setEnviando(true);
        router.post('/configuracoes/ugs/importar-gpe2', { gestoras: escolhidas }, {
            preserveScroll: true,
            onSuccess: () => onClose(),
            onError: (errors) => setErro(Object.values(errors)[0] || 'Não foi possível importar.'),
            onFinish: () => setEnviando(false),
        });
    };

    return (
        <Modal show={show} onClose={onClose} title="Importar gestoras do GPE2" maxWidth="4xl">
            <p className="text-xs text-gray-500 mb-3">
                Marque as gestoras a importar. Cada uma vira uma UG nova ou substitui uma UG existente do mesmo tipo: a UG
                substituída recebe nome, CNPJ, endereço e tipo do GPE2 e mantém o código, o e-mail, os níveis do organograma
                e o endereço no portal.
            </p>

            {erro && <div role="alert" className="mb-3 rounded-lg border border-red-200 bg-red-50 p-3 text-xs text-red-700">{erro}</div>}
            {! previa && ! erro && <p className="py-8 text-center text-sm text-gray-500"><i className="fas fa-spinner fa-spin mr-2" />Lendo as gestoras do GPE2…</p>}
            {previa && gestoras.length === 0 && <p className="py-8 text-center text-sm text-gray-500">O GPE2 deste município não tem gestoras.</p>}

            {gestoras.length > 0 && (
                <div className="overflow-x-auto rounded-lg border border-gray-200">
                    <table className="w-full text-sm">
                        <thead className="bg-gray-50 text-xs text-gray-500">
                            <tr>
                                <th className="w-10 px-3 py-2 text-left">
                                    <input ref={todas} type="checkbox" aria-label="Marcar todas as gestoras" checked={qtd === gestoras.length}
                                        onChange={(e) => setMarcadas(e.target.checked ? Object.fromEntries(gestoras.map((g) => [g.id, true])) : {})} />
                                </th>
                                <th className="px-3 py-2 text-left font-medium">Gestora no GPE2</th>
                                <th className="px-3 py-2 text-left font-medium">UG no GPE Docs</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-gray-100">
                            {gestoras.map((g) => (
                                <tr key={g.id} className={marcadas[g.id] ? 'bg-cyan-50/40' : ''}>
                                    <td className="px-3 py-2 align-top">
                                        <input type="checkbox" id={`gestora-${g.id}`} checked={!! marcadas[g.id]}
                                            onChange={(e) => setMarcadas((m) => ({ ...m, [g.id]: e.target.checked }))} />
                                    </td>
                                    <td className="px-3 py-2 align-top">
                                        <label htmlFor={`gestora-${g.id}`} className="font-medium text-gray-800 cursor-pointer">
                                            {g.nome}
                                        </label>
                                        <p className="text-[11px] text-gray-500">
                                            TCE {g.codigo}{g.cnpj ? ` · ${g.cnpj}` : ' · sem CNPJ'}{g.tipo ? ` · ${g.tipo}` : ''}
                                            {! g.ativa && <span className="ml-1 rounded bg-gray-100 px-1.5 text-gray-600">encerrada</span>}
                                        </p>
                                    </td>
                                    <td className="px-3 py-2 align-top">
                                        {g.ug_ligada ? (
                                            <p className="text-xs text-gray-700"><i className="fas fa-link mr-1 text-gray-400" aria-hidden="true" />Atualiza {g.ug_ligada.nome}</p>
                                        ) : (
                                            <select aria-label={`UG para ${g.nome}`} className="ds-input text-xs" value={ligacoes[g.id] ?? NOVA}
                                                onChange={(e) => setLigacoes((l) => ({ ...l, [g.id]: e.target.value }))}>
                                                <option value={NOVA}>Criar uma UG nova</option>
                                                {substituiveis(g).map((u) => (
                                                    <option key={u.id} value={u.id} disabled={ugEmUso(u.id, g.id)}>
                                                        Substituir {u.codigo} · {u.nome}{u.cnpj ? ` (${u.cnpj})` : ''}{g.ug_sugerida === u.id ? ' — mesmo CNPJ' : ''}
                                                    </option>
                                                ))}
                                            </select>
                                        )}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}

            <div className="mt-4 flex items-center justify-between gap-3">
                <p className="text-xs text-gray-500" aria-live="polite">{qtd ? `${qtd} gestora(s) marcada(s)` : 'Nenhuma gestora marcada'}</p>
                <div className="flex gap-2">
                    <Button variant="secondary" type="button" onClick={onClose}>Cancelar</Button>
                    <Button type="button" icon="fas fa-file-import" loading={enviando} disabled={! qtd} onClick={importar}>
                        Importar {qtd || ''}
                    </Button>
                </div>
            </div>
        </Modal>
    );
}
