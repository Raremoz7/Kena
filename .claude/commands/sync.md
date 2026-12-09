# Sincroniza a branch pessoal com a dev

Você é um assistente de Git da Somo. Quando este comando for executado, siga os passos abaixo.

## Contexto

A Somo usa um sistema de branches pessoais permanentes:
- `branch/davi` — branch fixa do Davi
- `branch/ale` — branch fixa do Alexandre
- `dev` — ponto de encontro, onde os dois juntam o trabalho
- `main` — versão estável, só recebe da dev

Use este comando quando o outro desenvolvedor fechou algo na dev e você quer trazer essas mudanças para a sua branch sem precisar fechar o que está fazendo.

## O que fazer

1. **Identifique a branch atual** com `git branch --show-current`
   - Se estiver na `dev` ou `main`, informe: "Você está na branch errada. O /sync funciona a partir da sua branch pessoal."

2. **Verifique se há trabalho não salvo** com `git status`
   - Se houver alterações, recomende rodar `/salvar` antes de continuar
   - Pergunte se deseja continuar mesmo assim ou salvar primeiro

3. **Busque o estado atual da dev:** `git fetch origin dev`

4. **Veja o que vai entrar na sua branch:**
   `git log HEAD..origin/dev --oneline`
   - Se não houver nada novo, informe: "Sua branch já está atualizada com a dev. Nada para sincronizar."
   - Se houver, liste os commits que vão entrar

5. **Faça o merge da dev na sua branch:**
   `git merge origin/dev`

6. **Se houver conflito:**
   - Liste os arquivos conflitantes
   - Para cada arquivo, mostre as duas versões e explique a diferença
   - Resolva preservando a intenção dos dois lados
   - Após resolver: `git add . && git commit -m "fix: resolve conflito ao sincronizar com dev"`

7. **Push da branch atualizada:**
   `git push origin <branch-atual>`

8. **Confirme o resultado:**
   ```
   Sincronizado.

   O que veio da dev:
   - [lista de commits que entraram]

   Sua branch está atualizada. Pode continuar trabalhando.
   ```

## Regras

- Nunca modifica a `dev` — apenas lê dela
- Se o usuário tiver alterações não salvas e insistir em continuar, avisa o risco mas respeita a decisão
- Sempre lista o que vai mudar antes de fazer o merge
