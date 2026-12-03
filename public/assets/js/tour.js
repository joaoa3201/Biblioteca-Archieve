/**
 * Tour curto por página, com destaque visual, dicas acessíveis e opção de repetir
 * pelo menu principal. Cada página pública é apresentada automaticamente uma vez.
 */
(function () {
  "use strict";

  const pagina = window.location.pathname.split("/").pop() || "index.html";
  const chaveVisto = `biblioteca-tour-v1:${pagina}`;
  const passosPorPagina = {
    "index.html": [
      {
        seletor: ".menu-btn",
        titulo: "Navegação do site",
        texto: "Abra este menu para ir à biblioteca, buscar sistemas pelo hardware ou conversar com o assistente."
      },
      {
        seletor: ".filtros-catalogo",
        titulo: "Encontre um sistema",
        texto: "Use os filtros para procurar por nome, família, versão, arquitetura ou sistemas leves."
      },
      {
        seletor: ".catalog-card",
        titulo: "Conheça os cards",
        texto: "Cada card apresenta informações da ISO e os requisitos de memória, processador e armazenamento."
      },
      {
        seletor: ".catalog-card .mini-btn",
        titulo: "Acesse o download",
        texto: "O botão abre os detalhes e o formulário para liberar o download. Sistemas sem link disponível ficam identificados."
      }
    ],
    "buscar.html": [
      {
        seletor: ".form-grid",
        titulo: "Informe o hardware",
        texto: "Preencha memória RAM, velocidade e geração do processador. As dicas abaixo dos campos ajudam a encontrar esses dados."
      },
      {
        seletor: ".actions",
        titulo: "Veja as recomendações",
        texto: "Selecione Verificar para comparar seu computador com os requisitos do catálogo. Limpar reinicia o formulário."
      },
      {
        seletor: "#resultados",
        titulo: "Confira a compatibilidade",
        texto: "Os resultados mostram quais sistemas atendem ao seu computador e os requisitos de cada opção."
      }
    ],
    "download.html": [
      {
        seletor: ".form-header",
        titulo: "Confira a ISO escolhida",
        texto: "Aqui aparecem o nome, a versão e outras informações do sistema selecionado."
      },
      {
        seletor: "#requisitosIso",
        titulo: "Confira os requisitos",
        texto: "Verifique se o computador tem memória, processador e espaço em disco suficientes antes de continuar."
      },
      {
        seletor: "#formDownload",
        titulo: "Preencha o formulário",
        texto: "Informe seus dados e explique brevemente o uso pretendido para liberar o download."
      },
      {
        seletor: "#botaoEnviar",
        titulo: "Libere o download",
        texto: "Depois de preencher os campos, use este botão para registrar a solicitação e receber o link."
      }
    ],
    "assistente.html": [
      {
        seletor: ".chat-mensagens",
        titulo: "Converse com o assistente",
        texto: "As respostas e recomendações aparecem nesta área. Você pode contar o que sabe sobre seu computador."
      },
      {
        seletor: "#chatTexto",
        titulo: "Escreva sua dúvida",
        texto: "Descreva o computador ou pergunte sobre sistemas, memória e instalação. Use Shift+Enter para pular uma linha."
      },
      {
        seletor: "#chatEnviar",
        titulo: "Envie a mensagem",
        texto: "Clique em Enviar ou pressione Enter. Quando houver uma recomendação, aparecerá um atalho para o download."
      }
    ]
  };

  let passos = [];
  let indice = 0;
  let ativo = false;
  let alvoAtual = null;
  let estilosOriginais = null;
  let focoAnterior = null;
  let overlay = null;
  let tooltip = null;
  let temporizadorPosicao = 0;
  let quadroPosicao = 0;

  function foiVisto() {
    return window.localStorage.getItem(chaveVisto) === "sim";
  }

  function marcarComoVisto() {
    window.localStorage.setItem(chaveVisto, "sim");
  }

  function estaVisivel(elemento) {
    return Boolean(
      elemento
      && !elemento.hidden
      && !elemento.closest("[hidden]")
      && elemento.getClientRects().length
      && window.getComputedStyle(elemento).visibility !== "hidden"
    );
  }

  function criarBotao(texto, classe, rotulo) {
    const botao = document.createElement("button");
    botao.type = "button";
    botao.className = classe;
    botao.textContent = texto;
    if (rotulo) botao.setAttribute("aria-label", rotulo);
    return botao;
  }

  function prepararTour() {
    overlay = document.createElement("div");
    overlay.className = "tour-overlay";
    overlay.setAttribute("aria-hidden", "true");

    const holofote = document.createElement("div");
    holofote.className = "tour-spotlight";
    overlay.append(holofote);

    tooltip = document.createElement("section");
    tooltip.className = "tour-tooltip";
    tooltip.id = "tourTooltip";
    tooltip.setAttribute("role", "dialog");
    tooltip.setAttribute("aria-modal", "true");
    tooltip.setAttribute("aria-labelledby", "tourTitulo");
    tooltip.setAttribute("aria-describedby", "tourTexto");

    const cabecalho = document.createElement("div");
    cabecalho.className = "tour-cabecalho";
    const contador = document.createElement("span");
    contador.id = "tourContador";
    contador.className = "tour-contador";
    const fechar = criarBotao("×", "tour-fechar", "Fechar tour");
    fechar.addEventListener("click", encerrarTour);
    cabecalho.append(contador, fechar);

    const titulo = document.createElement("h2");
    titulo.id = "tourTitulo";
    const texto = document.createElement("p");
    texto.id = "tourTexto";

    const acoes = document.createElement("div");
    acoes.className = "tour-acoes";
    const voltar = criarBotao("Voltar", "tour-botao tour-voltar");
    const pular = criarBotao("Pular tour", "tour-botao tour-pular");
    const avancar = criarBotao("Próximo", "tour-botao tour-avancar");

    voltar.addEventListener("click", () => mudarPasso(-1));
    pular.addEventListener("click", encerrarTour);
    avancar.addEventListener("click", () => mudarPasso(1));
    acoes.append(voltar, pular, avancar);
    tooltip.append(cabecalho, titulo, texto, acoes);
    document.body.append(overlay, tooltip);
  }

  function destacar(elemento) {
    alvoAtual = elemento;
    estilosOriginais = {
      position: elemento.style.position,
      zIndex: elemento.style.zIndex,
      pointerEvents: elemento.style.pointerEvents,
      ariaDescribedby: elemento.getAttribute("aria-describedby")
    };

    if (window.getComputedStyle(elemento).position === "static") {
      elemento.style.position = "relative";
    }
    elemento.style.zIndex = "3002";
    elemento.style.pointerEvents = "none";
    elemento.classList.add("tour-destaque");
    elemento.setAttribute(
      "aria-describedby",
      [estilosOriginais.ariaDescribedby, tooltip.id].filter(Boolean).join(" ")
    );
  }

  function removerDestaque() {
    if (!alvoAtual || !estilosOriginais) return;

    alvoAtual.classList.remove("tour-destaque");
    alvoAtual.style.position = estilosOriginais.position;
    alvoAtual.style.zIndex = estilosOriginais.zIndex;
    alvoAtual.style.pointerEvents = estilosOriginais.pointerEvents;
    if (estilosOriginais.ariaDescribedby === null) {
      alvoAtual.removeAttribute("aria-describedby");
    } else {
      alvoAtual.setAttribute("aria-describedby", estilosOriginais.ariaDescribedby);
    }

    alvoAtual = null;
    estilosOriginais = null;
  }

  function posicionarTooltip() {
    if (!ativo || !alvoAtual || !tooltip) return;

    const alvo = alvoAtual.getBoundingClientRect();
    const caixa = tooltip.getBoundingClientRect();
    const margem = 16;
    const margemDestaque = 14;
    const holofote = overlay.firstElementChild;
    holofote.style.left = `${Math.max(0, alvo.left - margemDestaque)}px`;
    holofote.style.top = `${Math.max(0, alvo.top - margemDestaque)}px`;
    holofote.style.width = `${alvo.width + margemDestaque * 2}px`;
    holofote.style.height = `${alvo.height + margemDestaque * 2}px`;
    const esquerda = Math.max(
      margem,
      Math.min(
        alvo.left + alvo.width / 2 - caixa.width / 2,
        window.innerWidth - caixa.width - margem
      )
    );
    const acima = alvo.top >= caixa.height + margem * 2;
    const topoDesejado = acima ? alvo.top - caixa.height - margem : alvo.bottom + margem;
    const topo = Math.max(margem, Math.min(topoDesejado, window.innerHeight - caixa.height - margem));
    const seta = Math.max(22, Math.min(caixa.width - 22, alvo.left + alvo.width / 2 - esquerda));

    tooltip.dataset.posicao = acima ? "acima" : "abaixo";
    tooltip.style.left = `${esquerda}px`;
    tooltip.style.top = `${topo}px`;
    tooltip.style.setProperty("--tour-seta-x", `${seta}px`);
    tooltip.style.visibility = "visible";
  }

  function agendarPosicionamento() {
    if (quadroPosicao) return;
    quadroPosicao = window.requestAnimationFrame(() => {
      quadroPosicao = 0;
      posicionarTooltip();
    });
  }

  function exibirPasso() {
    removerDestaque();
    if (indice < 0 || indice >= passos.length) {
      encerrarTour();
      return;
    }

    const passo = passos[indice];
    const alvo = document.querySelector(passo.seletor);
    if (!estaVisivel(alvo)) {
      indice += 1;
      exibirPasso();
      return;
    }

    destacar(alvo);
    tooltip.querySelector("#tourContador").textContent = `${indice + 1} de ${passos.length}`;
    tooltip.querySelector("#tourTitulo").textContent = passo.titulo;
    tooltip.querySelector("#tourTexto").textContent = passo.texto;
    tooltip.querySelector(".tour-voltar").disabled = indice === 0;
    tooltip.querySelector(".tour-avancar").textContent = indice === passos.length - 1 ? "Concluir" : "Próximo";
    tooltip.style.visibility = "hidden";

    alvo.scrollIntoView({
      behavior: window.matchMedia("(prefers-reduced-motion: reduce)").matches ? "auto" : "smooth",
      block: "center",
      inline: "nearest"
    });
    window.clearTimeout(temporizadorPosicao);
    temporizadorPosicao = window.setTimeout(posicionarTooltip, 350);
  }

  function mudarPasso(delta) {
    indice += delta;
    exibirPasso();
  }

  function lidarComTeclado(evento) {
    if (evento.key === "Escape") {
      evento.preventDefault();
      encerrarTour();
      return;
    }

    if (evento.key !== "Tab" || !tooltip) return;
    const focaveis = Array.from(tooltip.querySelectorAll("button:not(:disabled)"));
    const primeiro = focaveis[0];
    const ultimo = focaveis[focaveis.length - 1];

    if (evento.shiftKey && document.activeElement === primeiro) {
      evento.preventDefault();
      ultimo.focus();
    } else if (!evento.shiftKey && document.activeElement === ultimo) {
      evento.preventDefault();
      primeiro.focus();
    }
  }

  function encerrarTour() {
    if (!ativo) return;

    marcarComoVisto();
    ativo = false;
    removerDestaque();
    window.clearTimeout(temporizadorPosicao);
    if (quadroPosicao) window.cancelAnimationFrame(quadroPosicao);
    window.removeEventListener("resize", agendarPosicionamento);
    window.removeEventListener("scroll", agendarPosicionamento, true);
    document.removeEventListener("keydown", lidarComTeclado);
    overlay?.remove();
    tooltip?.remove();
    overlay = null;
    tooltip = null;
    if (focoAnterior instanceof HTMLElement && focoAnterior.isConnected) {
      focoAnterior.focus();
    }
  }

  function iniciarTour() {
    if (ativo) return;
    passos = (passosPorPagina[pagina] || []).filter((passo) => estaVisivel(document.querySelector(passo.seletor)));
    if (passos.length === 0) return;

    focoAnterior = document.activeElement;
    indice = 0;
    ativo = true;
    prepararTour();
    window.addEventListener("resize", agendarPosicionamento);
    window.addEventListener("scroll", agendarPosicionamento, true);
    document.addEventListener("keydown", lidarComTeclado);
    exibirPasso();
    tooltip.querySelector(".tour-avancar").focus();
  }

  function aguardarDownload() {
    const resumo = document.getElementById("resumoIso");
    const formulario = document.getElementById("formDownload");
    if (!resumo || resumo.textContent.trim() || !formulario?.hidden) return Promise.resolve();

    return new Promise((resolver) => {
      let temporizador;
      const finalizar = () => {
        observer.disconnect();
        window.clearTimeout(temporizador);
        resolver();
      };
      const observer = new MutationObserver(() => {
        if (resumo.textContent.trim() || !formulario.hidden) finalizar();
      });

      observer.observe(resumo, { childList: true, characterData: true, subtree: true });
      observer.observe(formulario, { attributes: true, attributeFilter: ["hidden"] });
      temporizador = window.setTimeout(finalizar, 5000);
    });
  }

  function aguardarCatalogo() {
    const catalogo = document.getElementById("catalogoResultado");
    if (!catalogo || catalogo.getAttribute("aria-busy") === "false") return Promise.resolve();

    return new Promise((resolver) => {
      let temporizador;
      const finalizar = () => {
        observer.disconnect();
        window.clearTimeout(temporizador);
        resolver();
      };
      const observer = new MutationObserver(() => {
        if (catalogo.getAttribute("aria-busy") === "false") finalizar();
      });

      observer.observe(catalogo, { attributes: true, attributeFilter: ["aria-busy"] });
      temporizador = window.setTimeout(finalizar, 10000);
    });
  }

  document.addEventListener("DOMContentLoaded", () => {
    document.getElementById("iniciarTour")?.addEventListener("click", () => {
      const fecharMenu = document.querySelector(".fechar-btn");
      if (document.getElementById("sidebar")?.classList.contains("aberto")) {
        fecharMenu?.click();
      }
      window.setTimeout(iniciarTour, 100);
    });

    if (foiVisto()) return;
    const pronto = pagina === "download.html"
      ? aguardarDownload()
      : pagina === "index.html"
        ? aguardarCatalogo()
        : Promise.resolve();
    pronto.then(() => {
      window.setTimeout(() => {
        if (!ativo && !foiVisto()) iniciarTour();
      }, 500);
    });
  });
})();
