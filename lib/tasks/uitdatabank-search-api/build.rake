namespace = File.basename(File.expand_path('..', __FILE__))

namespace "#{namespace}" do
  desc "Build binaries"
  task :build => ["#{namespace}:clean".to_sym] do |task|
    FileUtils.cd(ROOT_DIR) {
      system('composer install --no-dev --ignore-platform-reqs --optimize-autoloader --prefer-dist --no-interaction') or exit 1

      FileUtils.rm('features.dist.yml', :force => true)
      FileUtils.mkdir('log')
    }
  end
end
