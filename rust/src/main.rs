use std::env;
use std::process::Stdio;
use std::time::{Duration, SystemTime, UNIX_EPOCH};
use tokio::io::AsyncWriteExt;
use tokio::process::Command;
use tokio::signal;
use serde_json::Value;

#[tokio::main]
async fn main() -> Result<(), Box<dyn std::error::Error>> {
    println!("[Rust Daemon] Initializing...");

    // 1. Read environment variables configured by PHP
    let connection_name = env::var("RUST_QUEUE_CONNECTION").unwrap_or_else(|_| "redis".to_string());
    let queue_name = env::var("RUST_QUEUE_NAME").unwrap_or_else(|_| "default".to_string());
    let php_path = env::var("PHP_PATH").unwrap_or_else(|_| "php".to_string());
    let artisan_path = env::var("ARTISAN_PATH").unwrap_or_else(|_| "artisan".to_string());

    let redis_host = env::var("RUST_REDIS_HOST").unwrap_or_else(|_| "127.0.0.1".to_string());
    let redis_port = env::var("RUST_REDIS_PORT").unwrap_or_else(|_| "6379".to_string());
    let redis_password = env::var("RUST_REDIS_PASSWORD").unwrap_or_default();
    let redis_db = env::var("RUST_REDIS_DB").unwrap_or_else(|_| "0".to_string());
    let redis_prefix = env::var("RUST_REDIS_PREFIX").unwrap_or_default();

    // 2. Build Redis URL
    let redis_url = if redis_password.is_empty() || redis_password == "null" {
        format!("redis://{}:{}/{}", redis_host, redis_port, redis_db)
    } else {
        format!("redis://:{}@{}:{}/{}", redis_password, redis_host, redis_port, redis_db)
    };

    println!("[Rust Daemon] Connecting to Redis at {}...", redis_url);
    let client = redis::Client::open(redis_url)?;
    let mut con = client.get_tokio_connection().await?;
    println!("[Rust Daemon] Connected! Listening on queue: {}", queue_name);

    // 3. Setup key names
    let queue_key = format!("{}queues:{}", redis_prefix, queue_name);
    let delayed_key = format!("{}queues:{}:delayed", redis_prefix, queue_name);

    loop {
        tokio::select! {
            _ = signal::ctrl_c() => {
                println!("[Rust Daemon] Shutdown signal received. Exiting gracefully.");
                break;
            }
            res = pop_and_process(&mut con, &queue_key, &delayed_key, &connection_name, &queue_name, &php_path, &artisan_path) => {
                if let Err(e) = res {
                    eprintln!("[Rust Daemon] Error processing job: {}", e);
                    // Avoid tight looping on error (e.g. Redis disconnect)
                    tokio::time::sleep(Duration::from_secs(2)).await;
                }
            }
        }
    }

    Ok(())
}

async fn migrate_delayed_jobs(
    con: &mut redis::aio::Connection,
    queue_key: &str,
    delayed_key: &str,
) -> Result<(), Box<dyn std::error::Error>> {
    let now = SystemTime::now().duration_since(UNIX_EPOCH)?.as_secs();

    // Query for any due jobs in the delayed set
    let due_jobs: Vec<String> = redis::Cmd::new()
        .arg("ZRANGEBYSCORE")
        .arg(delayed_key)
        .arg("-inf")
        .arg(now)
        .arg("LIMIT")
        .arg(0)
        .arg(100)
        .query_async(con)
        .await?;

    for job in due_jobs {
        // Atomically remove from delayed and push to ready queue
        let _: () = redis::Cmd::new()
            .arg("ZREM")
            .arg(delayed_key)
            .arg(&job)
            .query_async(con)
            .await?;

        let _: () = redis::Cmd::new()
            .arg("RPUSH")
            .arg(queue_key)
            .arg(&job)
            .query_async(con)
            .await?;

        println!("[Rust Daemon] Migrated delayed job back to ready queue.");
    }

    Ok(())
}

async fn pop_and_process(
    con: &mut redis::aio::Connection,
    queue_key: &str,
    delayed_key: &str,
    connection_name: &str,
    queue_name: &str,
    php_path: &str,
    artisan_path: &str,
) -> Result<(), Box<dyn std::error::Error>> {
    // 0. Migrate any due delayed jobs back to the ready queue list
    let _ = migrate_delayed_jobs(con, queue_key, delayed_key).await;

    // 1. Block pop job from Redis
    // We use blpop with a timeout of 5 seconds so we can check for shutdown signals periodically
    let pop_res: Option<(String, String)> = redis::Cmd::new()
        .arg("BLPOP")
        .arg(queue_key)
        .arg(5)
        .query_async(con)
        .await?;

    let Some((_, raw_payload)) = pop_res else {
        return Ok(()); // Timeout, loop again
    };

    println!("[Rust Daemon] Popped job payload.");

    // 2. Parse and increment attempts count
    let mut payload: Value = match serde_json::from_str(&raw_payload) {
        Ok(val) => val,
        Err(e) => {
            eprintln!("[Rust Daemon] Failed to parse job JSON: {}. Payload: {}", e, raw_payload);
            return Ok(()); // Discard invalid JSON
        }
    };

    let attempts = payload["attempts"].as_u64().unwrap_or(0) + 1;
    payload["attempts"] = serde_json::json!(attempts);

    // Read execution limits from payload
    let max_tries = payload["maxTries"].as_u64().unwrap_or(3);

    // Set "final": true flag if this is the final attempt
    if attempts >= max_tries {
        payload["final"] = serde_json::json!(true);
    }

    let updated_payload = serde_json::to_string(&payload)?;

    // 3. Spawn the PHP child process
    println!("[Rust Daemon] Spawning PHP executor (Attempt {} of {})...", attempts, max_tries);
    let mut child = Command::new(php_path)
        .arg(artisan_path)
        .arg("rust-worker:execute")
        .arg(format!("--connection={}", connection_name))
        .arg(format!("--queue={}", queue_name))
        .stdin(Stdio::piped())
        .stdout(Stdio::inherit())
        .stderr(Stdio::inherit())
        .spawn()?;

    // 4. Write payload to PHP via stdin
    if let Some(mut stdin) = child.stdin.take() {
        stdin.write_all(updated_payload.as_bytes()).await?;
        stdin.flush().await?;
    }

    // 5. Wait for PHP process to exit
    let status = child.wait().await?;

    if status.success() {
        println!("[Rust Daemon] Job completed successfully.");
    } else {
        eprintln!("[Rust Daemon] Job process exited with failure.");

        // 6. Handle retries or let it fail
        if attempts < max_tries {
            let delay_seconds = 5; // Default retry backoff
            let now = SystemTime::now().duration_since(UNIX_EPOCH)?.as_secs();
            let execute_at = now + delay_seconds;

            println!("[Rust Daemon] Releasing job back to queue with {}s delay...", delay_seconds);

            // Add back to delayed set in Redis
            let _: () = redis::Cmd::new()
                .arg("ZADD")
                .arg(delayed_key)
                .arg(execute_at)
                .arg(updated_payload)
                .query_async(con)
                .await?;
        } else {
            println!("[Rust Daemon] Job exceeded max tries. Marked failed in database by PHP.");
        }
    }

    Ok(())
}