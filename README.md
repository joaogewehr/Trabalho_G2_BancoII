# Meu Tempo - Agenda de compromissos

Meu Tempo é uma aplicação de agenda em PHP 8.1 ou superior, integrada ao MongoDB Atlas para cadastrar compromissos e gerenciar individualmente as pessoas envolvidas.

## Executar no Windows

1. Habilite a extensão PHP `mongodb` (versão 2.5 ou superior). No Laragon, use **Menu > PHP > Extensions > mongodb**. Se não estiver disponível, instale o DLL da [versão compatível com seu PHP](https://windows.php.net/downloads/pecl/releases/mongodb/).
2. Crie um cluster MongoDB Atlas e um usuário de banco de dados (em **Database Access**). Em **Network Access**, permita o IP da máquina que executará a aplicação.
3. No Atlas, escolha **Connect > Drivers > PHP** e copie a connection string `mongodb+srv://...`.
4. Copie `.env.example` para `.env` e substitua `MONGODB_URI` pela connection string e os dados de exemplo do usuário e do cluster. O `.env` é ignorado pelo Git.
5. Execute `composer install` na pasta do projeto.
6. Execute `iniciar.bat` e acesse [http://127.0.0.1:8000](http://127.0.0.1:8000).
7. Para encerrar, volte ao terminal e pressione `Ctrl+C`.

O Composer instala a biblioteca oficial `mongodb/mongodb`. O iniciador carrega o DLL do driver automaticamente quando ele está na pasta de extensões do PHP.
As datas e os horários seguem o fuso `America/Sao_Paulo`. A URI e o banco também podem ser definidos nas variáveis de ambiente `MONGODB_URI` e `MONGODB_DATABASE`.

## Recursos

- Cadastro, listagem, edição e exclusão de compromissos.
- Data, horário, título e descrição para cada compromisso.
- Inclusão e remoção individual de pessoas em cada compromisso.
- Persistência remota em documentos MongoDB na coleção `appointments` do banco configurado (por padrão, `agenda`).

Cada compromisso é armazenado como um documento MongoDB. As pessoas ficam em uma lista própria dentro do documento, cada uma com identificador e nome. Não há armazenamento local alternativo: o sistema exige uma conexão MongoDB válida.

Se a senha do usuário do banco tiver caracteres especiais, codifique-os para URL antes de montar a connection string. Nunca publique nem envie o arquivo `.env`.
Sem uma URI válida, a aplicação mostra uma página de configuração em vez de usar um armazenamento local.
