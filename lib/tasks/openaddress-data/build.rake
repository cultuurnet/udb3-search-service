namespace = File.basename(File.expand_path('..', __FILE__))

namespace "#{namespace}" do
  desc 'Build binaries.'
  task :build => ["#{namespace}:clean".to_sym] do |task|
    FileUtils.cd(ROOT_DIR) {
      system('bin/download-openaddress.sh') or exit 1
    }
  end
end
